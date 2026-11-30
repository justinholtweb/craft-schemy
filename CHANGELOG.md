# Release Notes for Schemy

## 5.3.1 - 2026-11-30

### Added
- A **Collection** source for property mappings, which builds a list from child content: Matrix
  blocks (optionally of certain entry types), entries, users, assets or categories in relation
  fields, Table rows, Checkboxes and Multi-select options, lines of plain text, child or
  descendant entries, or live entries from a section. Field paths go through nested entries, e.g.
  `contentBuilder[faqBlock].faqs`. Each item becomes a `ListItem`, a reference to its own page's
  node, a node of its own type with its own property mappings, or a plain value, and the list can
  add `numberOfItems`. Item templates get `item`, `entry` and `loop`.
  ([#2](https://github.com/justinholtweb/craft-schemy/issues/2))
- Collections work on the Schema field (except listing a section's entries), in
  `schemy/schemas/export` and `import`, in GraphQL (`collection` on property rows, as JSON) and in
  `schemy_section_schema_set`.

### Changed
- Listing a section's entries in a collection needs permission to view that section's entries,
  including other people's. Without it, an existing collection can be kept unchanged, but not
  added or changed.
- Twig in collection item rows follows the same trust rules as other values on the section page.
- Collections saved by someone who isn't an admin, or on an entry whose Schema field doesn't allow
  Twig, read the page's own fields and nested entries, but only the title, URL, slug and dates of
  child entries, related entries, users, assets and categories, until an admin ticks **Run these
  values as Twig**.
## 5.3.0 - 2026-11-30

### Fixed
- The 5.3.0 tag was made from 5.2.0's code by mistake, so it has none of the changes listed under
  5.3.1. Update to 5.3.1.

## 5.2.0 - 2026-11-26

### Added
- Permissions: **Edit section and entry type schema** and **Edit site identity**, so people who
  aren't admins can manage schema. Schemy's sidebar item and screens follow them, and a section's
  schema also needs permission to view its entries.
  ([#1](https://github.com/justinholtweb/craft-schemy/issues/1))
- `php craft schemy/schemas/export` and `schemy/schemas/import`, to copy section schema and the
  identity between environments as JSON.

### Changed
- Section schema, entry type overrides and the site identity are now stored in Schemy's own
  table instead of project config, so they can be edited where `allowAdminChanges` is off. The
  update moves your existing config into the table and removes it from project config; run it in
  development and deploy as usual. The output switches and sidebar settings stay in project config.
- The MCP tools `schemy_sections_list`, `schemy_section_schema_set` and `schemy_identity_set`
  now need Schemy's permissions instead of an admin, and work where `allowAdminChanges` is off.
- `schemy_settings_get` returns the identity under `identity`, and `schemy_identity_set` returns
  only the identity.
- Twig in values saved on the section and identity pages by someone who isn't an admin isn't run:
  they're output as text, with `{{ siteName }}` and `{{ siteUrl }}` filled in, until an admin
  ticks **Run these values as Twig** on that page.
- `sections`, `identity` and `identityType` can no longer be set in `config/schemy.php`.

## 5.1.0 - 2026-11-25

### Added
- A schema validator, offline, that checks structure, likely typos in type and property names,
  ISO 8601 dates, absolute URLs, `@id` use, and the properties Google's rich results require or
  recommend. It's at **Utilities → Schema Validator**, under the Schema field's preview, in
  `php craft schemy/validate` (non-zero exit on errors) and in the `validator` service.
- GraphQL: a `schemy` query returns an entry's JSON-LD by ID or URI, or the site-wide nodes, and
  respects the schema's sections and sites. The Schema field returns its settings and the rendered
  `jsonLd`, and can be saved through mutations.
- Tools for Craft's MCP server: read and validate an entry's JSON-LD, list types and rich result
  rules, and, for admins, read and change section schema, site identity and settings.
- The Schema field describes its value to Craft's MCP entry tools.
- **Sidebar label**, **Sidebar icon** and **Custom SVG icon** settings to rename Schemy and change
  its icon in the control panel. Pasted SVG is sanitized every time it's drawn.

### Changed
- Schemy now requires Craft 5.12.1 or later.
- The field's **Preview JSON-LD** button is now **Preview and validate**.

### Fixed
- A settings save that failed validation no longer leaves the rejected values in place for the
  rest of the request.

## 5.0.0

Initial release.

- Schema.org JSON-LD for sections, including singles, channels and structures: pick a type and map
  each property to a field or a short Twig template.
- Entry type overrides within a section, since entry types are shared across sections in Craft 5.
- A Schema field for individual entries, with Inherit, Customize and Disable modes, additional
  JSON-LD nodes, and a preview of the output.
- Values shaped for the property they fill: ISO 8601 dates, `ImageObject`s from image assets,
  `Person`s from users, linked nodes from related entries, plain text from rich text.
- Dot paths for nested values (`address.streetAddress`) and repeated properties for lists.
- One linked `@graph` per page: site identity, `WebSite`, the entry and a `BreadcrumbList`, joined
  by `@id`.
- Autocomplete and suggested properties for common types, and any other type typed by hand.
- Automatic output in `<head>`, or `craft.schemy.render()`, `add()`, `setElement()` and `disable()`
  from templates, and a `beforeRenderGraph` event for plugins and modules.
- `</script>` in content can't close the tag, and a template value that fails to render is logged
  and skipped rather than breaking the page.
- Settings stored in project config. No database tables, no outbound requests.
