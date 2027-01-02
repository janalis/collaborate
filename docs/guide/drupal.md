---
description: Collaborate for Drupal, the drupal/collaborate module. Real-time collaborative editing in Drupal's administration on Claro or Gin. Shared drafts of entity forms, CKEditor 5, Paragraphs, presence and cursors, conflict review and notifications.
---

# Drupal

The [Collaborate module](https://www.drupal.org/project/collaborate)
(`drupal/collaborate`, or `janalis/collaborate_drupal` on Packagist) brings
the bundle to Drupal's administration, on Claro or Gin:

- **Shared drafts of content entity forms.** Editors of the same node (or
  term, media, block content, user…) share one draft: text fields, CKEditor
  5 fields as rich text, selects, checkboxes, radios, dates and
  autocompletes, the items of multi-value fields, added, removed and reordered, paragraphs and
  the entities Inline Entity Form's simple widget edits. Save goes
  through the entity form's own validation and submission; a new entity's
  form is drafted together through its invitation link and created once.
- **Presence and cursors.** Navigation's top bar shows who else is on the
  page; their pointers, carets and the field each one is in are drawn in
  their color.
- **Refreshed listings.** The content overview, views and entity pages
  reload when a save elsewhere changes what they show.
- **Notifications.** A bell in the top bar, topics each editor subscribes
  to, Drupal's queue for delivery, and web push.

![Alice's edit page in Claro: Bob's avatar in the top bar, his caret and mark on the title he is editing, his pointer, and the bar telling of unsaved changes](/screenshots/drupal.png)

Bob's selection in a CKEditor 5 body, as Alice sees it:

![A CKEditor 5 body in Claro: Bob's caret and the words he selected, drawn in his color, and the mark of the field he is in](/screenshots/drupal-rich-text.png)

An article saved outside the draft: the draft shows what differs before
anyone saves it.

![The review of an article saved elsewhere: the bar in its warning color, and the body's saved and draft versions with the changed word marked](/screenshots/drupal-conflict.png)

The bell in Navigation's top bar:

![The bell of the content overview open on three unread notifications of Bob's saves](/screenshots/drupal-notifications.png)

## Requirements

- Drupal 11.3 or later, or 12, on PHP 8.4+.
- MariaDB 10.6+, MySQL 8, PostgreSQL 16+ (Drupal 11's minimum) or SQLite
  3.35+: the module's tables live in the site's database.
- A hub: a [Mercure](https://mercure.rocks) hub (FrankenPHP's built-in one
  works), or the bundle's [WebSocket server](./websocket-hub), run with
  Drush.

## Install

```sh
composer require drupal/collaborate   # or janalis/collaborate_drupal, from Packagist
drush pm:install collaborate
```

Installing creates the module's tables, as the bundle maps them
(`collaborate_draft`…, `collaborate_notification`…, under the site's table
prefix). Grant the permissions:

| Permission | Lets a user |
|---|---|
| `use collaborate` | see who else is on a page, share the drafts of the entity forms they may edit, and hear of saves elsewhere |
| `receive collaborate notifications` | use the bell, choose its topics, and receive web push |
| `administer collaborate` | configure the module |

## The hub

Name it in `settings.php`, which keeps its secrets out of the exported
configuration. A Mercure hub:

```php
$settings['collaborate_mercure'] = [
  'url' => 'https://example.com/.well-known/mercure',  // where Drupal publishes
  'public_url' => 'https://example.com/.well-known/mercure', // where browsers subscribe; url when left out
  'jwt_secret' => getenv('MERCURE_JWT_SECRET'),
  // The claims a Mercure 1.0 hub asks of every token, as MercureBundle's jwt.claims.
  'claims' => ['iss' => 'drupal', 'aud' => 'https://example.com/.well-known/mercure'],
];
```

Until it is named, pages render, nothing reaches them, and the status
report says why.

The WebSocket hub instead, with the options of
[`collaborate.hub`](./configuration#hub):

```php
$settings['collaborate']['hub'] = [
  'transport' => 'websocket',
  'websocket' => [
    'public_url' => '/collaborate-hub',
    'secret' => getenv('COLLABORATE_HUB_SECRET'),
  ],
];
```

and run it as the [WebSocket hub](./websocket-hub) guide describes, with
`drush collaborate:hub:serve`.

`$settings['collaborate']` takes any option of the bundle's
[configuration](./configuration); the module's own choices (its services,
its permissions as the roles) win over it.

## Configuration

**Configuration → Content authoring → Collaborate**
(`/admin/config/content/collaborate`) sets who sees the others and how,
shared drafts, refreshed listings and notifications. Its `advanced` key,
in the exported `collaborate.settings`, takes any other option of the
bundle, such as notification topics and types, and overrides the module's
defaults (the grant cache, the notifications layout) but not what the form
sets. The options of Symfony's forms and Doctrine's flushes
(`updates.path_pattern`, `routes`, `association_depth`, `ignored_fields`,
`drafts.position_field`, `drafts.rich_text.schema_option` and
`ckeditor_version`) change nothing under Drupal, whose entity forms and
hooks the module uses instead, and neither do the ones the module decides
(`bridge`, `identity`, `access`, `role`, `notifications.role`, and
`cursors.regions`, which the form sets). Its services (`cursors.places`,
`notifications.bus`, `notifications.locales`) are the module's too, unless
settings.php names others. The status report names
any of these the site sets where it changes nothing.

```yaml
# config/sync/collaborate.settings.yml
notifications:
  enabled: true
advanced:
  notifications:
    topics:
      content: { label: Content }
    types:
      saved: { topic: content, sentence: '%name% saved %title%.' }
```

The bundle's configuration tree validates every option. Saving the form
rebuilds the container, which the services read their options from.

## What the module does

| Part | Role |
|---|---|
| `CollaborateServiceProvider` | Loads the bundle's services into Drupal's container, from the options above, and points them at the module's adapters: the current account and its permissions, Drupal's CSRF tokens, `t()`, its URL generator and its database (through Doctrine DBAL, and an entity manager for the notifications). |
| Entity forms | Describes a content entity form's fields by their `name`, marks its items and form (`data-collaborate`), begins the locked save when a signed submission validates, lets a page older than its entity go on when all that was saved since is in the draft, and completes the save once the entity is saved. Answers the page's refresh (`X-Collaborate-Refresh: 1`) with the form's configuration and token. |
| Item keys | Keys the items of a multi-value field of unlimited cardinality, so the draft shares them as a collection: see below. |
| Entity hooks | Tell the bundle what an insert, update or delete changed: the entity type for the listings, the entity's draft for its editors. |
| Page | Attaches the module's script and an import map (the bundle's modules, served by the module; Drupal's CKEditor 5 build as `ckeditor5`), renders the layer at the bottom of the page, and marks the page (`data-collaborate-page`). |
| Navigation top bar item, blocks | Who else is here, and the bell. Without Navigation, place the *Collaborate: who else is here* and *Collaborate: notifications* blocks in the administration theme's header. |
| Queue worker `collaborate` | Writes the notifications and sends the web pushes, on cron or `drush queue:run collaborate`. A push the push service could not take is tried again for a day, less and less often. |
| Cron | Purges the drafts saved or abandoned long enough ago, and the expired form grants from their cache table. |
| Translations | The bundle's sentences go through `t()` in the `collaborate` context; one the site has not translated is read in the bundle's catalogue of the language (English and French ship), so a French site needs no import. A translation entered in Drupal wins. |
| Drush | `collaborate:hub:serve`, `collaborate:purge`, `collaborate:push:setup`. |

## Multi-value fields

Drupal numbers a field's items by their position, and renumbers them when
it rebuilds the field ("Add another item", Remove, a reorder). The module
gives each item of a field of unlimited cardinality a key instead: the page
names the item's controls by it (`field_tags[p0][target_id]`), Drupal reads
the submission back by the positions it built the form with, and the key
rides on the item through Drupal's rebuilds.

- **Typing in the empty row** Drupal renders below the items, or in the one
  "Add another item" adds, makes it an item: the others see it in their own
  empty row, or in one their page asks Drupal to add.
- **Remove** removes the item for everyone: their page presses the item's
  Remove button.
- **A reorder** (dragging an item, or its weight) moves it for everyone.
- **Save** stores the items the draft holds, and records their keys in
  their saved order: a page opened afterwards keys them the same way.

Fields of limited cardinality show all their rows; they are shared row by
row. File and image fields upload on their own and are not keyed.

### Who shares a list

A multi-value field is shared whole, or not at all: a draft cannot tell an
item a colleague just added from one its reader may not see. It is shared with
the editors who may use every text format, and create and edit every type of
paragraph or inline entity, that its items may have, and who may edit each item
it holds and each of their fields. The others edit the field on their own page,
as without a draft.

- Limit the formats a field of texts takes (its **Allowed text formats**) to
  ones its editors may use: a field that takes them all is shared only with
  those who may use them all.
- A list whose form disables or hides, in some item, a control that the draft
  would share in another is not shared either. One that the field's settings
  hide in every item (a link's text) closes nothing.
- A list whose items hold a list (paragraphs in a paragraph) is shared only when
  that one's form hides nothing at all, its settings included: an image's
  alternative text, which Drupal hides until there is an image, closes it.
- A list is not shared while it holds an item in a format, or of a type, its
  field no longer takes, or when it takes a paragraph type that may contain
  itself.
- A module that removes a control from an item's form (`unset()`), instead of
  denying access to it, is not noticed: use `#access`, or an access hook.

## Paragraphs and inline entities

A [Paragraphs](https://www.drupal.org/project/paragraphs) field's
paragraphs are its items: each one's subform is shared as the other fields
are, under the paragraph's key.

- **Adding a paragraph** ("Add Text") adds one of its type to the others'
  pages: its key names its type (`n<type>-<uuid>`), and their page asks
  Drupal for one under that key. The draft knows each type's subform from
  the start, whichever paragraphs the article holds.
- **Removing one**, or **reordering** them, does so for everyone.
- On a shared form, paragraphs **stay open**: a closed paragraph has no
  controls to show the others' edits in, and Paragraphs would save it as it
  was. The buttons that collapse, duplicate or convert a paragraph, and
  drag-and-drop mode, are left out; the form display's edit mode is `open`
  for the editors who collaborate.

![An article's paragraphs on Alice's page: the quote Bob just added and wrote in, with his mark](/screenshots/drupal-paragraphs.png)

[Inline Entity Form](https://www.drupal.org/project/inline_entity_form)'s
**simple** widget is a multi-value field whose items are the referenced
entities' forms: they are shared [the same way](#who-shares-a-list), and the entities a page adds
inline are created once, by the save.

## Translations

Each translation of an entity has a draft of its own, from the moment its
form is opened to add it: those who edit the French form share the French
text, and those on the original another. A save of one tells the others'
editors, whose fields may be shared between languages (Content
Translation's settings).

## Saving after a colleague

Drupal refuses to save a page older than its entity ("The content has either
been modified by another user…"). A shared page holds what its colleagues
saved through the draft, so it may be saved without a reload, when all that
was saved meanwhile is in the draft.

The module decides it on the server: the page carries a keyed digest of what
it loaded that the draft does not hold (a media library's selection, a date
left out, a field the form does not show, another translation), and the save
compares it with the stored entity's. When they differ, Drupal's refusal
stands, and the colleague's change is kept. So it is for a term, a block or a
media item, whose form Drupal would save over the change. Reload the page: its
draft still has the unsaved changes.

What an editor's page could not show counts as out of the draft too: a list not
shared with them, a text whose format they switched, an option they are not
offered.

## Text formats

A formatted text is shared by the pages that show it in the same format: what is
written in one never enters another but through the filter Drupal applies as a
format is switched.

- Switching a text's format takes it out of the page's draft until the form is
  opened again, also when the form comes back with an error or adds an item; its
  other fields stay shared. The format itself is never shared.
- While Drupal asks to confirm a format, nothing is written to the text nor sent
  from it. When a colleague wrote in it meanwhile and the change is cancelled,
  the page's draft stops, and its form saves the ordinary way.
- Once a text is saved in another format, the pages that still show the former
  one stop their draft, and ask for a reload.
- On a new entity, editors whose default formats differ each write a text of
  their own: the first save keeps its author's.

::: warning Updating from a version that shared the formats
Save or discard the open drafts before you update the module: the formatted texts
they hold unsaved are not taken over.
:::

## Limits

- A field whose name is in
  [`drafts.sensitive_fields`](./configuration#drafts) never enters the draft,
  in a paragraph or an entity edited inline too: save a value from the page it
  was typed on, as the others' do not show it.
- A paragraph added, removed or reordered by a colleague counts as changed out
  of the draft: the pages opened before are to be reloaded before they save.
- The server orders the edits of a rich text without knowing its editor's
  elements: an edit naming one the page's editor does not have stops that page's
  draft, its content kept, rather than dropping it. The pages of one format have
  the same editor, so only a module that changes it by user, or a forged request,
  leads there.
- Access that depends on what an item says (a hook reading its text) is known
  once the item is saved: until then, and until an open page takes the saved
  record, a list shared with an editor shares it.
- A select or radios share the options each editor is offered: one that a
  colleague chose and this editor is not offered is not shown, and
  [holds their Save](./shared-drafts#choices) until they pick one of theirs. One
  whose options a script changed in the page shares those its form was built
  with.
- Each of a field's checkboxes is shared on its own, and one an editor is not
  offered is not on their page: a colleague who saved it has the page refused as
  older than its record, until it is opened again.
- A form whose selects hold more than 256 KiB of options keeps those past it out
  of its draft, and the whole list of one that is in a list.
- A list of paragraphs whose types hold nothing the draft shares (an image alone)
  is not shared; one of a type without any field (a divider) is.
- Comment forms are not shared, nor are front-end forms.
- Inline Entity Form's **complex** widget is not shared: the forms it opens
  over AJAX are the editor's own, and the field holds what the last save
  sent.
- A field's `#states` that names another field's item by its position no
  longer finds it: the item's controls are named by their key.
- A date with a time is not shared with an editor whose time zone is not the
  site's: Drupal shows it in each editor's own, and the same text would be
  another moment. Their page saves the time it shows, not one changed in the
  draft.
- On a new entity's form, a date that starts at the present second ("Authored
  on") is each page's own: the entity is created with the one on the page that
  saves it.
