---
title: Configuration
slug: configuration
order: 20
summary: Section and entry type schema, site identity, and the output switches.
---

## Section schema

**Schemy → Sections** lists every section, grouped into singles, channels and structures. Each
section takes a schema type and a list of property mappings. Leave the type blank and the
section outputs no main entity.

A mapping is a property name plus a source:

| Source | What it does |
| --- | --- |
| Field | Reads a custom field from the layout, or one of `title`, `url`, `slug`, `postDate`, `dateCreated`, `dateUpdated`, `expiryDate`, `author` |
| Template | Renders a Twig object template against the entry, e.g. `{title}` or `{{ entry.summary }}`. Plain text works too. |
| Collection | Loops over items (Matrix blocks, related entries, Table rows, options, child entries or a section's entries) and outputs a list. See [Collections](https://justinholt.com/plugins/craft-schemy/docs/configuration#collections). |

Field values are converted based on what the property expects:

| Value | Becomes |
| --- | --- |
| Date | ISO 8601 string |
| Image asset on an image property (`image`, `logo`, …) | `ImageObject` with URL, width, height and alt text as caption |
| Any other asset | Its URL |
| User | `Person` with their full name |
| Related entry on `author`, `publisher`, `location`, … | `Person`, `Organization` or `Place` with name and URL |
| Related entry elsewhere | Its title |
| Rich text | Plain text, tags stripped |
| Dropdown, checkboxes, radio buttons | The option labels |
| Several values | A list |

### Nested values and lists

Property names accept dot paths, so `address.@type` → `PostalAddress` plus
`address.streetAddress` → `{street}` builds a nested `PostalAddress`.

Mapping the same property twice outputs a list, which is how you give `sameAs` several URLs.

### Structured output from a template

If a template's output starts with `{` or `[` and parses as JSON, Schemy inserts it as data
instead of a string. For most lists, a [collection](https://justinholt.com/plugins/craft-schemy/docs/configuration#collections)
does this without Twig.

```twig
{{ entry.faqs.all()|map(f => {
    '@type': 'Question',
    name: f.question,
    acceptedAnswer: {'@type': 'Answer', text: f.answer|striptags}
})|json_encode }}
```

## Collections

Some properties take a list of nodes built from child content: `itemListElement` on an
`ItemList`, `mainEntity` on an `FAQPage`, `employee` on an `Organization`. The **Collection**
source builds that list without Twig. Pick where the items come from, what each item becomes,
and map the item's own properties.

### Where the items come from

| Items from | What it loops over |
| --- | --- |
| A field path | A field on the entry, followed through nested entries. See below. |
| Child entries | The entry's children, in a structure section |
| Descendant entries | All entries below it, in a structure section |
| Entries in a section | Live entries from a section, optionally limited to some entry types, with an order and a limit. Not available on the per-entry field. |

A **field path** is field handles separated by dots. Each step can keep only some nested entry
types by handle, in square brackets:

| Path | Items |
| --- | --- |
| `faqs` | The rows of a Table field |
| `team` | The entries, users, assets or categories in a relation field |
| `contentBuilder[faqItem]` | Matrix blocks of the `faqItem` type |
| `contentBuilder[faqBlock].faqs` | The Table rows of every `faqBlock` block |
| `contentBuilder[jobOverview].jobs` | The entries picked in every `jobOverview` block |
| `contentBuilder[faq\|question]` | Blocks of either type |
| `amenities` | The selected options of a Checkboxes or Multi-select field |
| `usps` | The lines of a multi-line Plain Text field |

A path can go through Matrix fields, Content Block fields and relation fields, up to four steps.
It stops at Table rows, options and text. Expired and disabled entries are left out, and a list has at most 100
items.

### What each item becomes

| Each item becomes | Output |
| --- | --- |
| A ListItem | `{"@type": "ListItem", "position": 1, "name": …, "url": …}`, with name and URL from the item. Google's advice for overview pages is to list the items here and keep their full markup (a `JobPosting`, say) on their own pages. |
| A reference | `{"@id": "<item URL>#main"}`, pointing at the node Schemy outputs on the item's own page |
| A node of its own type | A node of the type you give (`Question`, `Person`, `HowToStep`, …), built from the item rows |
| A plain value | The first item row's value, or the item itself: an entry's title, an option's label, a line of text |

Tick **Add `numberOfItems`** to output the count next to the list. For
`mainEntity.itemListElement`, it goes on `mainEntity`.

### Item properties

Item rows work like the section's rows, read from each item instead of the page:

- **Item field** takes a handle. For an entry, that's any of its fields or `title`, `url`,
  `postDate` and the other attributes. For a Table row, a column handle. For an option, `label` or
  `value`. For a line of text, `value`. For a user, `fullName`, `firstName` or `lastName`. Some
  rows can only read a related element's attributes, not its custom fields; see
  [Permissions](https://justinholt.com/plugins/craft-schemy/docs/configuration#permissions).
- **Template** renders Twig with `item` (the item), `entry` (the page), and `loop.index`,
  `loop.index0`, `loop.first`, `loop.last` and `loop.length`. The `{title}` shorthand reads from
  the item. The same Twig trust rules as the section's own rows apply (see
  [Permissions](https://justinholt.com/plugins/craft-schemy/docs/configuration#permissions)).

Values are converted the same way as everywhere else: dates, images, rich text and options. An
item whose Item field rows all come back empty, such as a blank Table row, is skipped.

### Example: an FAQ from a Table field in a Matrix block

Type `FAQPage`, with one row: `mainEntity`, **Collection**, path `contentBuilder[faqBlock].faqs`,
each item becomes a node of type `Question`, with these item rows:

| Property | Source | Value |
| --- | --- | --- |
| `name` | Item field | `question` |
| `acceptedAnswer.@type` | Template | `Answer` |
| `acceptedAnswer.text` | Item field | `answer` |

```json
{
  "@type": "FAQPage",
  "mainEntity": [
    {
      "@type": "Question",
      "name": "Can I work remotely?",
      "acceptedAnswer": { "@type": "Answer", "text": "Yes, up to three days a week." }
    }
  ]
}
```

Since 2023, Google shows FAQ rich results only for well-known government and health sites. The
markup is still valid schema.org, and other search engines and AI assistants still read it.

### Example: a job overview

Type `CollectionPage`, with `mainEntity.@type` → Template `ItemList`, and
`mainEntity.itemListElement` → **Collection**, path `contentBuilder[jobOverview].jobs` (or
**Entries in a section**, `Jobs`, newest first), each item becomes a ListItem, with
**Add `numberOfItems`** ticked:

```json
{
  "@type": "CollectionPage",
  "mainEntity": {
    "@type": "ItemList",
    "itemListElement": [
      { "@type": "ListItem", "position": 1, "name": "Frontend developer", "url": "https://example.com/jobs/frontend-developer" },
      { "@type": "ListItem", "position": 2, "name": "Project manager", "url": "https://example.com/jobs/project-manager" }
    ],
    "numberOfItems": 2
  }
}
```

Collections can't be nested, and the site identity can't use them.

## Entry type overrides

On a section's page, each of its entry types can switch on its own schema. In Craft an entry
type can belong to several sections, so the override is scoped to this section only. Your
`article` type can be a `NewsArticle` in News and a `BlogPosting` in Blog.

## Site identity

**Schemy → Site Identity** describes who runs the site: usually an `Organization`, a specific
business type such as `LocalBusiness` or `Restaurant`, or a `Person`. It appears on every page,
and creative works such as articles use it as their `publisher`.

Identity values are always templates, and they render per site, so `{{ siteName }}` and
`{{ currentSite.handle }}` give each site its own identity.

## Output switches

**Settings → Plugins → Schemy** has four switches (on Craft 5: **Schemy → Settings**):

| Setting | Default | |
| --- | --- | --- |
| Output automatically | On | Adds the script tag to `<head>` on every front-end page |
| Include site identity | On | The Organization/Person node |
| Include WebSite | On | A WebSite node for the current site |
| Include breadcrumbs | On | A BreadcrumbList from the home page and, in structures, the entry's ancestors |

## Sidebar label and icon

Under **Control Panel** on the same page, **Sidebar label** renames Schemy in the control panel
sidebar (say, to "Structured Data"), **Sidebar icon** picks any control panel icon, and **Custom
SVG icon** takes a pasted `<svg>` element instead, sanitized every time it's drawn. Leave them
empty for the defaults. They're stored in project config with the other settings, as `navLabel`,
`navIcon` and `navIconSvg`. An override in Craft's own Settings → Control Panel Navigation wins
over these.

## Where things are stored

Section schema, entry type overrides and the site identity are content, so they're stored in
Schemy's own database table. They can be edited in any environment, including production with
`allowAdminChanges` off, by anyone with the permissions below.

The output switches and the sidebar label and icon are plugin settings. They're stored in project
config and deploy with the rest of your schema. With `allowAdminChanges` off, that page is
read-only: change it locally and deploy.

> Before Schemy 5.2.0 (and 6.0.0-beta.2), section schema and the identity were project config
> too. The update moves them into the table for you.

## Permissions

Under **Schemy** in a user group's or user's permissions:

| Permission | Lets people |
| --- | --- |
| Access Schemy | See Schemy in the sidebar (Craft adds this one for every plugin) |
| Edit section and entry type schema | Use **Schemy → Sections**, and the matching MCP tools, for sections whose entries they can view |
| Edit site identity | Use **Schemy → Site Identity**, and the matching MCP tool |

Mapped field values end up in each page's public JSON-LD, so a section's schema can only be
edited by people who can also view its entries. Admins have all of them. The **Schema Validator** utility has Craft's usual utility permission,
and the settings page is admin-only.

Template values on these pages can use Twig, but only an admin's. When someone who isn't an
admin saves a page, Twig in its values isn't run: they're output as text, with only
`{{ siteName }}` and `{{ siteUrl }}` filled in. Map entry values with the **Field** source instead.
(Even Twig's sandbox would let a template reach related data, such as an author's email, and
publish it.)

The page shows a note while that's the case. It stays that way when an admin saves the page,
until the admin ticks **Run these values as Twig** after checking them, or no value contains Twig.
This covers collection item rows too.

A [collection](https://justinholt.com/plugins/craft-schemy/docs/configuration#collections) that lists **Entries in a section** publishes that section's
entries, so it needs permission to view them, including other people's (**View entries** and
**View other users' entries**). Someone without it can keep such a collection exactly as an admin
set it up, but can't add one or change it.

Collections saved here by someone who isn't an admin, and collections typed on an entry whose
Schema field doesn't allow Twig, read only the page's own content: the page's fields and its
Matrix blocks and Content Blocks (and a section's entries, checked as above). Child entries and
related elements (entries picked in a relation field, users, assets, categories) give only their
title, URL, slug and dates, and a field path doesn't follow their fields, because they can hold
details the person who saved the rows can't see. Users give their name. The page shows the same
note as for Twig until an admin ticks **Run these values as Twig**, which lifts both limits.

## Moving schema between environments

Since section schema and the identity no longer travel with `project.yaml`, export them from one
environment and import them into another:

```sh
# Craft 5
php craft schemy/schemas/export --file=schemy.json
php craft schemy/schemas/import --file=schemy.json

# Craft 6
php artisan schemy:schemas:export --file=schemy.json
php artisan schemy:schemas:import --file=schemy.json
```

Sections and entry types are matched by UID, then by handle. Sections not in the file are left
as they are. The file records which rows were saved by non-admins, and an import keeps that; add
`--trusted` to vouch for every row in a file you've checked.

## Config file

The plugin settings can be overridden in `config/craft/schemy.php` (on Craft 5: `config/schemy.php`):

```php
<?php

return [
    'includeBreadcrumbs' => false,
];
```
