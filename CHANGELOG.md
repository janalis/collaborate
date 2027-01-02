# Changelog

All notable changes to `janalis/collaborate`. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/);
versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.8.0] - 2027-01-02

### Security

- In an EasyAdmin autocomplete that renders its items as HTML, a choice a peer
  picked shows as plain text: the label their browser sent was inserted as
  markup, and could run a script in the pages of the other editors.
- Drupal: a multi-value field is shared only with editors who may use every text
  format and create and edit every paragraph type and field its items may have,
  and may edit every item it holds. Drupal withheld such an item from them, but
  the draft took it for one a colleague could have added since: it gave their
  page the item's text, and took edits of it that colleagues then saw and saved.
  Affected: sites whose editors do not all have the same text formats, or the same
  access to paragraphs, their types or their fields. The other editors now edit
  the field on their own page only. To share a list of texts with them, limit the
  formats its field takes ("Allowed text formats") to ones they may use.
- Drupal: a formatted text is shared only between pages that show it in the same
  format, and its format is no longer shared. An editor could change the format
  on a colleague's page through the draft, and content that Drupal filters when a
  format is switched came back unfiltered from the draft: markup written in a
  filtered format, a script included, could be run on the page of an editor with
  a less filtered one, and be saved in it. Affected: sites whose editors do not
  all have the same text formats. The page that switches a text's format now keeps
  that text to itself until it is opened again, and its save stops the draft of
  the pages that still show the former one. Save or discard the open drafts before
  updating: the formatted texts they hold unsaved are not taken over.
- A select, radios or checkboxes take from the draft only the choices their editor
  is offered, and a page shows no other. An editor could send a value their form
  does not offer, such as a state whose transition is not theirs: it was selected
  on the page of a colleague who has it, whose Save then applied it. Affected:
  applications and sites that offer different choices to different editors. A
  Symfony form names those its page lists, without a query of its own, and a
  Drupal form its options; a field that lists a part of them alone (an EasyAdmin
  autocomplete, `choice_lazy`) takes any value, as before. An option a script of
  your page adds stays on that page until it is saved: set
  [`collaborate_open_choices`](https://janalis.github.io/collaborate/guide/shared-drafts#choices) on its field
  to share it. Another integration may sign a field's `options` (`DraftJournal`).

### Fixed

- **Data loss.** A form collection edited by reference (`by_reference: true`,
  Symfony's default) keeps the record's own Doctrine collection: a save replaced
  it, and under `orphanRemoval` an unchanged save deleted every row of it, or
  failed without a setter. As in Symfony, the record's adder and remover are then
  not called, which that replacement did: set `by_reference: false` if your adder
  sets the owning side, or the entries an editor adds are saved without it.
- A validation error of a collection entry shows by the entry's field when the
  record stores its entries in a plain array or through an adder and a remover: it
  showed on the whole form.
- A save no longer answers a 500 after it stored the record when the draft cannot
  read the record back; the failure is logged. On a New page, saving again
  created the record twice.
- A draft reads the saved record as the form does: through a field's `getter` or a
  custom data mapper, which failed the save, and with any scalar as the string its
  control shows. A number or boolean in a custom field type was a conflict after
  every save, and so was each entry of a Doctrine collection with a transformer.
- A Gedmo translatable property declared private in a parent class has its own
  draft per locale: its locales shared one, so a French page showed the English
  draft's text, and a false conflict.
- A plain-text removal that counts more characters than the text holds is refused
  with a 400 however large the count: the largest integers answered a 500.
- Lists refresh for the changes of every entity manager: a worker read the
  associations of the first one to flush, and missed the others' lists.
- Drafts are dated in UTC instead of the process's time zone, which Drupal sets to
  each user's: a colleague in another zone could find a draft written a moment ago
  idle, and compact it under the page still editing it. A draft's date is in the
  old zone until its next write.
- A draft's first page dates the record by when it read it, not by when it joined:
  an outside write between the two was no conflict for the page that read it, and
  a headless session's save could overwrite it.
- The first edits of two drafts' source fields no longer deadlock on MariaDB and
  MySQL.
- On SQLite, a draft's write no longer fails with "database is locked" when the
  application writes between the journal's first read and its write: it waits.
- On PostgreSQL, a page that joins or polls a draft while a peer writes reads it
  at one moment: the reply could hold edits newer than the revision it named, and
  the page applied them twice.
- Drupal: opening a shared form no longer blanks its dates, which the next Save
  stored. Each date and time starts from the stored one; a draft kept from
  before takes the stored ones when it is opened. A time stays out of the draft
  for an editor whose time zone is not the site's, and so does a date that
  starts at the present second ("Authored on") on a new entity's form.
- Drupal: each translation of an entity has a draft of its own. They shared the
  original's, so opening one showed the other's text, and saving stored it in
  the wrong language. The original keeps the draft it had.
- Drupal: the pending revision of moderated content is saved from a shared form.
  The save compared the draft with the published revision, and was refused.
- Drupal: posting a comment no longer answers a 500 to those who may collaborate.
  Comment forms are not shared, and a form submitted without a draft is not
  compared with one.
- Drupal: a menu link is added to the menu its form was opened for. Its save
  compared the draft with a bare new link, of the Tools menu, and was refused.
- Drupal: "Save and go to list" (terms) and "Save and configure" (blocks)
  complete the draft as Save does, instead of leaving its changes unsaved.
- Drupal: the module's connection takes the PDO options of settings.php, as
  Drupal's own does: a database that requires TLS refused it.
- Drupal: cron deletes the expired grants of shared forms, which each page load
  added to the cache table for good.
- Drupal: an editor invited to a new entity's draft can save it, and a new entity
  whose address has a query (`?destination=`) keeps its draft. The form posted to
  an address naming the draft twice, or inside another parameter, and was refused.
- Drupal: a new entity whose form has a default relative to now (a date "+7 days"),
  and a translation being added by who may administer nodes, can be saved. Each
  Save opens the form again, seconds later: its dates then read as changed
  outside the draft, for good. A new entity's page takes the draft's defaults,
  so an invited editor's own (the author) are no conflict either; the "Authored
  on" of a translation being added stays out of its draft.
- Drupal: a term's parents, the choice of any select or radios, an emptied
  number and a decimal (2.5 and 2.50) no longer differ from the saved record
  once saved. The save recorded them in another form than the next page read,
  which then told of a conflict and refused to save until it was reviewed.
- Drupal: an editor still on the page after a colleague saved can save too,
  when all the colleague changed is in the draft. Drupal refused it as
  "modified by another user"; it still does when anything else changed. A term,
  a block or a media item is refused then too: its form, which posts no date,
  saved over a colleague's change out of the draft.
- A cursor event holding a number JSON cannot carry (`1e999`) no longer stops
  the WebSocket hub: it is dropped and counted as invalid. Any other failure on
  a client's message now costs that client its connection, logged, not the hub.
- A message sent to the WebSocket hub in endless empty fragments no longer fills
  its memory: each fragment held counts for 256 bytes of `max_message_size`.
- Cursors over the WebSocket hub work with a `cursors.throttle` above 2000 ms: the
  hub dropped every event.
- The guide and nginx's example write `socket_mode` as `0o660`: YAML reads `0660`
  as a string, which the configuration refuses.
- The Traefik example names its network `web`, as the hub's label does.
- `collaborate.hub.websocket.max_message_size` is 8448 bytes at least, instead of
  1024: a page whose subscriber token did not fit reconnected forever. A lower
  value is refused: raise it, or leave the default of 16384.
- A push the push service could not take (a timeout, a 429 or a 5xx) fails its
  `SendWebPush` message, which Messenger retries as the guide says: it was lost.
  One refused for good (`PushResult::Refused`, new: a 400, 403 or 413, unusable
  keys) is not retried. A `PushSenderInterface` of your own that answers `Failed`
  for such a refusal is retried too: answer `Refused`.
  This takes a `SendWebPush` routed to a transport: unrouted, a push that fails
  is logged and dropped, as before. On Drupal, cron tries it again for a day, less
  and less often.
- Through a bus with the `doctrine_transaction` middleware, a push is sent to its
  transport once its notification is committed: another worker could take it
  before, find no notification and drop it.
- A page whose WebSocket had gone silent (a device waking up, a connection a NAT
  dropped) asks again for the notifications and saved views it may have missed
  once its new socket opens.
- A pointer scrolled out of sight, covered or gone no longer shows again at its
  old place when another collaborator moves.
- A hidden tab no longer shows its reader as present when a collaborator edits the
  field it had the focus in.
- "Also open by" goes in the dialog open here, not in a closed one of the same kind
  that comes before it in the page.
- A pointer on a radio button, or on any control whose siblings share its `name`, no
  longer shows on the first of them.
- A name or a topic label holding `$&` or `$$` is written as it is in the sentences of
  the presence and of the notification topics.
- The bell no longer goes back to an older list and count when two answers of the
  server cross.
- "Mark all as read" in the bell leaves the keyboard focus in the menu, on its next
  item, instead of losing it with the button.
- The bell follows the hub again once a page entered without loading
  (`collaborate:enter`) brings a new grant, after its old one was refused.
- A web push is no longer lost when the page that has the focus renders no bell: the
  system shows it.
- The page of all notifications keeps the older ones its reader scrolled to when a
  notice comes, and no longer misses a notice that comes while it waits for the
  server.
- A notification leads only to a relative URL or an `http(s)` one: the `Notifier`
  refuses any other scheme with an `\InvalidArgumentException`, and the bell, the
  page and the service worker follow no such link of an older row (`javascript:`
  ran in the page of its reader).
- A caret in right-to-left text stands where its reader has it, not one character
  further.
- A caret at the start of a wrapped line shows there where the lines are closer than their
  text is high. It showed at the end of the line, or not at all.
- In Firefox, a caret at the start of a wrapped right-to-left line shows at the line's right
  edge, not one character to the left.
- On a device web push reaches, a notification whose count came while the page had not the
  focus, and its push once it had it back, is shown by the system. Nothing showed it.
- On the page of all notifications, the older ones loaded while scrolling show as read,
  or leave, when they are read or cleared on another page. They stayed as they were
  until the page was loaded again.
- A form control a host renders again (Drupal's "Add another item") keeps what
  was typed or picked in it and not sent yet. It was replaced with the draft's
  value, and every later Save waited 10 seconds for the control gone.
- A batch the server refuses again on the draft the page has already read waits
  before it is sent again, and the fields of a removed collection entry are
  forgotten even when the host rendered the collection without it. An edit
  pending in such an entry was sent without pause.
- A page that cannot show an entry a peer added (its collection has no
  prototype, one that renders no entry, or no place for its entries) stops
  following the draft and blocks Save. It deleted the entry for everyone.
- `HeadlessSession.pause()` holds the peers' edits of a replay already under way.
- A Save whose answer opens in another window or a frame, or that leaves the
  page where it is (a download), no longer ends the page's sharing. A page
  still there 60 seconds after its Save shares its edits again.
- A field a script wrote without an event while it had the focus no longer stops
  the draft when a peer's edit arrives.
- While the server fails, a page asks it less and less often, up to every
  `drafts.replay.disconnected` seconds (5). It asked about seven times a second.
- A page back through the back/forward cache follows the draft's stream again
  even when the server fails as it refreshes. It stayed without one.
- A second Save within 60 seconds of one that left the page where it is sends first what
  was typed in between. It was posted without reaching the draft, and then shown twice.
- The first paragraph added to an empty Drupal Paragraphs field shows on the other
  editors' pages. The field has no table body until then, and their pages had no place
  for the entry.
- A Save refused because a peer's edit came while the page was already reading the draft
  reads it again and goes on, instead of asking to save again.
- In an EasyAdmin autocomplete that renders its items as HTML, a choice a peer picked whose
  label holds no text (an image alone, or markup longer than the label may be) shows its
  id instead of nothing.
- A form control a host takes out of the page and puts back later is followed again. What
  was typed in it was not sent, and was lost when the page reloaded on its own.
- A name holding `$&` or `$$` is written as it is where the bar says who saved, created or
  discarded a draft.
- On Drupal, an item or a paragraph a colleague adds while the page waits for an
  answer of Drupal's own ("Add another item" just pressed, say) is added once that
  answer is there, and so is a removal. The page stopped following the draft.
- Drupal: a field named in `drafts.sensitive_fields` is out of the draft in a
  paragraph or an entity edited inline too, where its value was shared. So are
  the rows of a list of such a name.
- Drupal: the formatted texts of a multi-value field are shared as rich text when
  CKEditor 5 edits them, as a single one is. They were shared as plain text, and
  the draft stopped as the page opened.
- On Drupal, saving a page whose select, or list, has too many options for it to
  share leaves a colleague's unsaved choice in the draft: it was replaced by what
  the page showed.

### Removed

- The `$ownerMappers` argument of `CollaborateFormExtension`, which the EasyAdmin
  bridge alone set: the form's own data mapper tells what it did. An application
  whose service definition names the argument drops it.

## [0.7.4] - 2026-12-22

### Changed

- The bundle's Doctrine mappings no longer set `alias`, deprecated by DoctrineBundle
  3.4 (Doctrine ORM 3 has no entity namespace aliases).

## [0.7.3] - 2026-12-22

### Changed

- Cursors no longer look for outlined fields across the whole page on every
  layout frame while no peer is in a field and none was outlined. On a page of
  about 100,000 elements that query took about 1.7 ms, some six times per
  keystroke.
- A source's tracked range, read for its start or end, and an edit of the source
  no longer scan a whole span of text for characters beyond the BMP: a span's
  code point count against its length tells. On a 900 KB source, some 10 ms a
  keystroke.

## [0.7.2] - 2026-11-30

### Changed

- A concurrent edit of an older clock, which reads its source's history whole,
  no longer reads the stored index first: the field's row keeps the latest clock
  (`sourceClock`), which replays do not send.

## [0.7.1] - 2026-11-30

### Changed

- A source field's stored index is packed into lists of strings and integers,
  half its size, and stored again once it falls 4 operations behind instead of
  32; an undo no longer reads the index it rebuilds. At 3,000-4,000 edits a
  MariaDB append takes 3.9-4.0 ms on average instead of 7.7-7.9 ms (a median of
  2.4 ms instead of 7.2-7.4 ms), and 24-25 ms in 0.6.2 when timed on the same
  machine (0.7.0's notes said 29-31 ms, timed under a heavier load); at
  8,000-9,900 edits, 8.7-9.0 ms instead of 15.0-15.6 ms. An index stored by
  0.7.0 is rebuilt once, on its field's next edit; while 0.7.0 and this version
  serve one database side by side, each rebuilds the other's.

## [0.7.0] - 2026-11-30

### Added

- `HeadlessDraft` is a service of the bundle, and `HeadlessSession`
  (`draft/headless-session.js`) runs a headless source's replay and append loop
  against the host's endpoints.
- The Drupal module checks the account's update access to the record a draft
  grant signs on every draft request, and so admits headless sessions on
  Drupal entities.
- `make bench` times the journal; pull requests mutation-test their changed lines.

### Changed

- A typed source edit is placed through an index of the history instead of
  replaying it: 0.5 ms instead of 23-25 ms of PHP, and 0.2 ms instead of 8-11 ms
  in the browser, at 6,000-9,000 edits. A source field's row no longer copies its
  history, which its journal batches hold, and the index has a table of its own
  (`collaborate_draft_source_index`), stored again every 32 operations: at
  3,000-4,000 edits a MariaDB append takes 7-9 ms instead of 29-31 ms, and a
  replay of an unchanged source 0.1-0.3 ms.
- Peers' carets in a text control are measured from one copy of it a frame (3
  layouts instead of 2N+1), a WebSocket notice is parsed once, joins during a
  session request share the next one, and a stalled session request is given up
  after 10 seconds.

### Upgrading

- Create the `collaborate_draft_source_index` table
  (`Janalis\Collaborate\Entity\DraftSourceIndex`): generate a migration
  (`doctrine:migrations:diff`) or copy its DDL from `docs/schema.sql`. The
  Drupal module creates it in `collaborate_update_11001()` (`drush updb`).
  Until the table exists, source fields refuse their edits.

## [0.6.2] - 2026-11-26

### Added

- Headless collaborative source sessions for custom editors, with record-scoped
  authorization, compact grants and exact-revision save checkpoints.
- Public native text and source adapters. Source transactions preserve peer
  insertions through selective undo, track ranges and capture composition edits.
- Separate source request and journal limits for large documents, without
  increasing ordinary form limits, plus a two-view host integration example.
- Explicit headless reconciliation of external storage changes, with storage-read
  timestamps and digest-based replay to omit unchanged source snapshots.

### Fixed

- Source adapter callbacks preserve committed edits and undo history when a
  subscriber or scheduler throws; rejected and unchanged edits do not consume clocks.
- Unicode source projection reuses codepoint indexes across spans.

## [0.6.1] - 2026-11-24

### Fixed

- `cursors/geometry.js` loads without a document again, as a host's Node
  scripts import it (a Playwright helper reading `CURSOR_SHAPES`): since 0.5
  it asked the page's bridge as it loaded, and threw `document is not
  defined`. Without a document, the layer names no bridge.

## [0.6.0] - 2026-11-23

### Added

- `Draft\FieldNames`: the names a draft gives a collection's keys, its
  entries' memberships, an entry added later and a rich-text field's source
  mode, which the form extension, the journal and the Drupal module now all
  build through it instead of spelling them each.
- `Draft\DraftExceptionInterface` and its exceptions: the journal and
  `DraftSave` refuse with `DraftConflictException` (409),
  `DraftBusyException` (503), `DraftTooLargeException` (413) and
  `InvalidDraftEventException` (400). Each extends the Symfony HTTP exception
  thrown before, so code catching `ConflictHttpException` and the like keeps
  working; `RecordAlreadyCreatedException` is now a `DraftConflictException`.
- `Updates\SavedChanges`: how a bridge records what a save changed, for the
  response to announce, instead of writing the bundle's request attributes.
  `DraftSave::begin()` takes the form's snapshot as its fifth argument.
- `Notification\Preferences::subscribers()`: which of several users are
  subscribed to a topic, a thousand per query.
- A bell says whether its stream is open with `data-connected` on its root
  (`true` or `false`), as the cursors' layer does.

### Changed

- **Breaking:** an editor's readiness is told by the `Collaborate` plugin,
  through what `session.editorConfiguration(field)` hands it as
  `collaborate`: the host no longer calls `session.editorReady(name)`, which
  is removed. A host whose editor cannot be created calls
  `shared.collaborate?.failed()` (or still `session.editorFailed()` to stop
  the draft whatever the field), and `shared.collaborate?.release()` when the
  editor is gone: the draft stops waiting for it at once if the field left the
  form; otherwise the field's next editor has `drafts.replay.next_editor_grace`
  (10 seconds) to take the wait, or the draft, which cannot follow the field
  without one, stops. Each editor settles its own wait: a
  later editor of the field, or the field's removal, makes the earlier
  editor's ready or failure tell the draft nothing, and the earlier editor
  follows nothing: a removed entry's late editor no longer releases the form
  for the entry added again under its key, nor takes its edits. An earlier
  editor destroyed once a later one registered no longer unregisters it, and
  removing an entry stops the wait for its editors still starting. An editor
  asks `collaborate.current()` before it follows the draft, and is said ready
  only once it registered. Drupal: a field whose text format is switched to
  one without CKEditor 5, or rebuilt with such a format, stops the draft,
  which cannot follow it; switched to another CKEditor 5 format, the form
  waits for its editor. An editor Drupal fails to create as it attaches,
  even once it followed the draft, stops it: Drupal keeps no such editor.
  On every host, a rich field whose editor is not ready within
  `drafts.replay.next_editor_grace` of the join, or of the
  `editorConfiguration()` that asked for it, stops the draft too, unless the
  field left the form: a field no editor comes for (Drupal leaves one whose
  format has no CKEditor 5 bare) no longer holds the form inert for good. A
  field the draft follows as text gets no editor handle; `session.follows(field)`
  says whether the draft follows a field. An editor asked for on a field the
  draft follows as text (a Drupal format switched to CKEditor 5) stops the
  draft: what is typed there would not be shared. Drupal: a formatted text's
  value whose format has an editor the draft does not follow (another than
  CKEditor 5, or CKEditor 5 with `drafts.rich_text` off) stays out of the draft
  with its format, its summary in it, and another editor taking a field the
  draft follows stops the draft. A save waits for editors at least as long as
  they are given to come; one under way as the draft stops for an editor posts
  the form as usual, and a draft stopped so leaves none of the save fields an
  earlier Save added. A Save whose button left the form meanwhile (its actions
  rendered again) posts nothing and says so in the console, rather than run
  another button: pressing Save again posts it. A save waits for editors as
  long as each is given, never less; a page restored from the back/forward
  cache gives them their whole time again. A field whose editor is asked for
  ten times, none ready, stops the draft (a host re-creating it in a loop).
  Drupal: its editors are watched on every page, whenever they come, through
  `Drupal.editorAttach` before it attaches one (an AJAX response's libraries
  included), so a shared form that comes in a dialog follows its draft, typed
  empty rows included; the format a rebuilt form shows decides how a value is
  shared when the field offers it.
- Drupal: a list set in a higher layer of the options (the form, then
  settings.php) replaces the one below whole: an `advanced` list no longer
  shows through a shorter one. So do the maps the bundle replaces whole from
  one file to the next (`cursors.regions`, `cursors.popups`,
  `notifications.topics`, `notifications.types`), an empty one clearing the
  map below; an empty array leaves any other map as it was.
- Drupal: a shared rich-text field whose draft scripts fail to load gets
  Drupal's own editor instead of none, and one whose editor Drupal fails to
  create, at once or before it is ready, is left as Drupal leaves it: either way
  the form stops following its draft with its controls released, where it
  stayed inert, and the console says why. The draft loads apart from the
  editor plugin: a form whose draft follows no rich-text field keeps
  following it without Drupal's CKEditor build, a build that arrives later
  serves the next field, an attach Drupal replaced or detached meanwhile (a
  text format switched, an AJAX rebuild) creates no editor and tells the
  draft nothing, the draft no longer waits for the editor of a field a rebuild
  removed or a format without CKEditor took off, two shared forms on a page
  attach their fields apart, and
  a rebuild no longer binds controls to a draft that stopped.
- Drupal: the status report also names the options the module decides over
  every layer (`bridge`, `identity`, `access`, `role`, `notifications.role`,
  `cursors.regions`), and its services (`cursors.places`,
  `notifications.bus`, `notifications.locales`) when set in the `advanced`
  tree, which they win over; settings.php may still name others.
- Drupal: the `advanced` settings override the module's defaults (the grant
  cache, the notifications layout), and the status report warns of the
  options the module reads nothing of. It no longer sets
  `updates.path_pattern`, which only the Doctrine change collector it
  removes reads.
- `notifications/topics.js` and `notifications/page.js` no longer start the
  page's bells when imported: their helpers moved to
  `notifications/shared.js`. A page that shows a bell loads `bell.js`, as the
  bundle's entry points do.
- The draft endpoint and the hub check the CSRF token, and the draft
  endpoint its rate limit, before reading the JSON body: a forged request
  with a malformed body is refused with 403 instead of 400.
- An append reads its own field and the members of the entries it sits in,
  not every collection member of the draft: about 20 times faster on a
  draft of 2000 entries (7 ms to 0.35 ms, `tests/bench/journal-append.php`),
  the same on a small one.
- `Notifier::notifyAll()` reads the recipients' subscriptions in one query
  and flushes their rows once, before any of their pages is told: 200
  recipients took 13–17 ms instead of 350–680 ms. Through a bus, it still
  sends one message per recipient.

- `notifications.enabled` set to an environment variable is refused with an
  `InvalidConfigurationException`: it decides the notification services and
  their Doctrine mapping as the container is built, and the placeholder was
  silently read as off. Set it to `true` or `false`.
- A draft's named lock no longer asks the database its name on every lock
  and unlock: the name is read once until the journal is reset (once per
  request in a worker).
- `bridge()` parses the layer's `data-config` again only once it changes,
  not on every row, entry and caret lookup.
- The pointers read the open popup in their next frame instead of on every
  mutation of the page, which laid the page out each time.
- Drupal's refresh answer carries `Vary: X-Collaborate-Refresh`, as
  EasyAdmin's does.
- Every script is type-checked (`checkJs`): `DraftSession` declares the
  fields the other modules set on it, a refused request throws an
  `HttpError` with its `status`, and the push worker reads its scope
  through a declared type.

### Removed

- **Breaking:** the deprecated names of the classes 0.5 moved,
  `Janalis\Collaborate\EasyAdmin\{EasyAdminFormContext,SaveSubscriber,DraftRefreshSubscriber}`
  (now under `Bridge\EasyAdmin`) and `EasyAdmin\UpdatesSubscriber` (now
  `Updates\UpdatesSubscriber`), and `CollaborateBundle::REGIONS`:
  `Bridge::EasyAdmin->regions()`.
- `DraftSession::editorReady()`: the `Collaborate` plugin tells the draft
  its editor is ready.
- `assets/drupal.js`: the Drupal module loads its own entry,
  `drupal/js/collaborate.js`, which registers the Drupal bridge.

### Fixed

- A Save that cannot post (its button left the form, or the draft's save
  fields could not be written) says in the bar to save again, instead of only
  in the console; a failure of the server's part of a Save (the network, the
  server) says offline as before, and one without an HTTP status is said once
  in the console. A record refresh whose JSON the network cut says offline
  instead of stopping the draft as denied; a grant renewal that fails, a
  sign-in on another origin included, still stops it as denied.
- A CKEditor 5 editor destroyed before it sent its last edits (a field's
  format switched, by a script, within the 150 ms edits wait), Markdown typed
  in its source included, hands them to the field's next editor, which takes
  them over as its own: sent, retried and rebased on others' edits as any of
  its edits. Before, they were lost. Meanwhile the next editor is awaited as
  any is, a Save with it; none coming in time, the draft stops and the form
  saves the ordinary way, its field holding that text. Made on an earlier
  version (the next editor typed already, or followed others' edits since),
  they are rebased over what it applied since, as a peer's edits are. A Save
  waits, as long as for an editor, for a replaced editor holding edits to go,
  and sends them.
- A Save under way as an editor goes holding edits (a format switched) waits
  for the field's next editor, as any Save waits for editors, and sends what
  it takes over before posting. A grant renewal that fails for the server's
  sake (busy, down), whose answer the network cut, or while the browser knows
  it is offline says offline and is retried, instead of stopping the draft as
  denied; a refusal, or a failure as the network's while online (a sign-in on
  another origin), still stops it.
- A save field a host moved into another form is taken out of it as that
  form posts, or as the draft writes its save fields again: it would post the
  draft's grant and revision there.
- A Save failing for a bug of the page's own as it reaches the server says
  to save again, the error in the console, instead of "connection
  interrupted": the network's failures (reaching the server, reading its
  answer) are told apart where they happen.
- A draft reloading its page stops and says so. A page that stays (a
  leave-page prompt answered by staying) keeps telling its user to reload, and
  its Save posts the form the ordinary way, without the draft's save fields.
- The notice a draft leaves for the reload it asks for is said by that reload
  only (a reload, within a minute): a page that stayed, opened again later,
  says nothing stale.
- A shared draft that stops while an editor is still awaited (access
  denied, the draft full or discarded) releases the form's controls, which
  stayed inert until the page was reloaded; one about to reload keeps them
  inert, as what is typed would be lost. A collection entry added again
  under the key of one removed awaits its own editor.
- A new record whose identifier is a UUID or ULID (a Stringable `Uid`, or
  any value object) is recorded as created by its draft, and saved views of
  it are announced; `Draft\RecordId::string()` is the one conversion the
  three callers share. A key derived from an association is the associated
  entity's own identifier, a lazy-loading proxy's included, as Doctrine's
  unit of work flattens it: never the entity's label.
- Web push builds its HTTP client once, not on every push.
- Drupal: a sentence of the bundle the site has not translated is read in
  the bundle's catalogue of the language, so a French site shows the shared
  draft's bar in French without importing anything; a translation entered
  in Drupal still wins. `pt-br` (or `pt_BR`) reads `collaborate.pt_BR.yaml`,
  else `collaborate.pt.yaml`.

## [0.5.2] - 2026-11-19

### Added

- `Hub\Notice::draft()`, `records()`, `updates()` and `notifications()`: the
  bundle's notices, each naming its channel and no content.

### Changed

- Clearing notifications takes a CSRF token (`collaborate-notification-clear`,
  the settings' `clearToken`, as `X-CSRF-Token` or a `_token` field): a
  forged request could delete every notification of the user who sent it.
  Reading and unreading still take none. A host that posts clear requests
  itself sends the token.
- A Save no longer reads and re-encodes the whole draft journal to count
  its bytes: it adds what it records.
- `CollaborateFormExtension` takes the `FormDraft` service, the draft of
  the root form, in place of the five services it built its own from
  (`DraftSave`, the router, the CSRF token manager, the translator, the
  logger).
- A second Save of a new record's draft throws
  `Draft\RecordAlreadyCreatedException`, a `ConflictHttpException` as before:
  the save tells it from other conflicts by its class, not its message.
- The presence avatars stay as they are when a peer moves to another record
  or popup: only the menu shows where peers are. The marks still follow.
- The hub's error messages name the hub, not cursors: "Hub request is too
  large.", "Invalid hub CSRF token.", "Hub rate limit exceeded.", "Invalid
  hub session drafts.". The hub's guard, sessions and Mercure transport,
  the draft controller, `FormDraft` and the Twig extension read the time
  from the `clock` service.
- Mago formats, lints and analyzes the Drupal module too, in its CI job
  against the test site's Drupal (`make drupal-quality`,
  `mago.drupal.toml`); the analyzer's known issues in the module are kept
  in `mago.drupal-baseline.toml`, and new ones fail.
- CI keeps Composer's downloads, Chromium and the FrankenPHP binary between
  runs; FrankenPHP's version and checksum live in the browser setup action
  alone, and its download is checked against the release's SHA-256.

### Fixed

- The notification and web push actions accept exactly the actions their
  routes name. Drupal matches paths whatever their case, so another spelling
  reached them and was taken for another action: `UNSUBSCRIBE` subscribed,
  `CLEAR` cleared. It now answers 404.
- A saved view no longer reloads over a navigation under way when a save is
  heard meanwhile, follows the page a host entered without loading, takes an
  untouched range or colour input for no typed text, keeps an embedded list
  with text typed in it when another window takes the focus, and still
  refreshes when the browser refuses to store its scroll position. A stored
  view of another shape is ignored.
- Peers no longer see a focused button as the field someone is in.
- A page opened while another editor's Save was under way could show a
  collection entry that Save added twice, and save it twice: it named the
  saved entry by its record before the Save recorded the draft's key for it.
  A page now waits for a Save of its draft under way, as long as a Save may
  hold the draft, before it reads the keys of the entries Saves created.
- Release notes broke their lines where the changelog wraps them: GitHub
  keeps a release body's line breaks. The release tool joins each wrapped
  paragraph and list item onto one line in the notes; the changelog keeps
  its wrapping.

## [0.5.1] - 2026-11-10

### Added

- The Drupal module's drupal.org project page: its logo (`drupal/logo.png`),
  a description that says what it solves, needs and leaves out
  (`drupal/README.md`), and screenshots taken in the Drupal test site
  (`tests/screenshots/drupal/`, retaken by the screenshots workflow).

### Fixed

- The others' carets and pointers were never drawn in Drupal's content
  area: a region whose selector matches nested elements (the Drupal
  bridge's `.region-content, .layout-region--main, main`) named a path from
  the match nearest the element, which the other page looked for under the
  outermost one. A path is now named from the root the other page resolves
  it from.

## [0.5.0] - 2026-11-10

### Added

- **Bridges**, the admin the pages belong to
  ([guide](https://janalis.github.io/collaborate/guide/bridges)):
  `collaborate.bridge`, `auto` by default (`easyadmin` when EasyAdminBundle
  is registered, `none` otherwise), `easyadmin` or `none`. A bridge loads
  its admin's services and sets the default `cursors.regions` and the
  scripts' profile, which reads its markup. The resolved bridge is the
  `collaborate.bridge` parameter and the layer's `bridge`.
- **A Drupal module**, `janalis/collaborate_drupal` (`drupal/`), for Drupal
  11.3+ and 12 on Claro or Gin
  ([guide](https://janalis.github.io/collaborate/guide/drupal)): shared
  drafts of content entity forms (CKEditor 5 fields as rich text), the others
  in Navigation's top bar, refreshed listings, the bell, on the bundle's own
  services in Drupal's container. Configured from
  `/admin/config/content/collaborate` and `settings.php`; Mercure or the
  WebSocket hub (`drush collaborate:hub:serve`); notifications through
  Drupal's queue. The items of multi-value fields are shared as a
  collection, keyed through Drupal's rebuilds ("Add another item", Remove,
  a reorder), and so are paragraphs (any type a peer adds) and the entities
  Inline Entity Form's simple widget edits. On MariaDB, MySQL, PostgreSQL or
  SQLite sites.
- **PostgreSQL and SQLite**: the draft journal speaks each platform's SQL
  where they differ (`Draft\Dialect\`: upserts, row locks, and named locks:
  PostgreSQL's advisory locks, a lock file on SQLite), and the entity mapping
  drops MySQL's binary collations and `DATETIME(6)` on the other platforms
  (`Doctrine\PortableSchema`). MariaDB and MySQL schemas are unchanged.
- A bridge's script profile can add and remove a collection's entries itself
  (`collections.entry`, `create`, `remove`) when its collections have no
  prototype, and name the child it numbers after a reorder
  (`collections.position`).
- The Drupal module is published from `drupal/`, released with the bundle
  under the same version: a split repository for Packagist
  (`janalis/collaborate_drupal`) and the drupal.org project
  (`drupal/collaborate`). Merge requests and issues opened on drupal.org are
  mirrored to GitHub, where the module is developed
  ([contributing](https://janalis.github.io/collaborate/contributing/drupal)).
- `@janalis/collaborate/collaborate.js`, the entry point of any admin, and
  `registerBridge()`, which describes an admin's markup to the scripts.
- `data-collaborate-page="<entity>:<index|detail|edit|new>"` on a page's
  body says what it shows: the saved-view refresh reloads a marked list or
  detail page of any admin.
- `data-collaborate-submitter` on a save button: the bar's Save stands for
  it.
- `Security\CurrentUserInterface`, `Draft\RecordIdentifierInterface` and
  `Draft\FormDraft` (a form's draft whatever builds the form), and the
  `collaborate_trans` filter and `collaborate_csrf()` function the bundle's
  templates now use, for hosts other than a Symfony kernel.

### Changed

- Without a bridge, the defaults are no longer EasyAdmin's: `cursors.regions`
  defaults to `modal`, `header`, `content` and `body` (`dialog[open],
  .modal.show`, `body > header, [role=banner]`, `main, [role=main]`), the
  scripts read the bundle's own markup (`data-collaborate-row`,
  `data-collaborate-entry`), and the saved-view refresh reloads the pages
  that say what they show. EasyAdmin's are unchanged.
- The EasyAdmin services moved to `Janalis\Collaborate\Bridge\EasyAdmin\`
  and `UpdatesSubscriber` to `Janalis\Collaborate\Updates\`;
  `config/services/easyadmin.php` is `bridge_easyadmin.php`.
- The controllers, the hub guard, the Twig extension, the form extension and
  the notification access read the user through `CurrentUserInterface`
  (Symfony's security helper, `SymfonyCurrentUser`), and `DraftSave` the
  record's id through `RecordIdentifierInterface`.
- `_cursors.scss` loads EasyAdmin's header rules from `_easyadmin.scss`.

### Deprecated

- `Janalis\Collaborate\EasyAdmin\{EasyAdminFormContext,SaveSubscriber,DraftRefreshSubscriber,UpdatesSubscriber}`:
  aliases of their moved classes, removed in 0.6.
- `CollaborateBundle::REGIONS`: `Bridge::EasyAdmin->regions()`.

### Fixed

- The `report` draft action, which a page sends when it stops following its
  draft, reached no route: `collaborate_draft` accepts it.

### Upgrading

- A host without EasyAdmin whose pages relied on EasyAdmin's default regions
  or markup sets `cursors.regions`, or `collaborate.bridge: easyadmin`; its
  pages import `@janalis/collaborate/collaborate.js` (`easyadmin.js` reads
  EasyAdmin's markup).
- A host that wants its own lists refreshed marks them
  `data-collaborate-page`.
- A host that constructs the services itself passes a `CurrentUserInterface`
  (`new SymfonyCurrentUser($security)`) where it passed Symfony's
  `Security`.
- A host that overrides the bundle's templates replaces `|trans({}, 'collaborate')`
  with `|collaborate_trans` and `csrf_token()` with `collaborate_csrf()`, or
  keeps Symfony's.

## [0.4.1] - 2026-11-09

### Added

- A page that stops following its draft as incompatible reports why: the
  `report` draft action logs its cause (`refused`, `version`, `replay`,
  `schema` or `prototype`), field, HTTP status and detail with its draft
  and editor at error level on the `collaborate` channel, and the page's
  console names it. Halts the page decided itself left no trace on the
  server.

### Changed

- An append for a field outside the form's grant is refused as
  `Collaborate field "<name>" is not in this form.` instead of the generic
  invalid-event message.

## [0.4.0] - 2026-11-08

### Added

- **A WebSocket hub**, as an alternative to Mercure
  ([guide](https://janalis.github.io/collaborate/guide/websocket-hub)):
  `collaborate.hub.transport: websocket` and a server shipped in the
  bundle, `bin/console collaborate:hub:serve` (ReactPHP: `react/http`,
  `react/socket`, `react/stream`, `ratchet/rfc6455`,
  `symfony/http-client`). Pages subscribe over one socket with a token
  bound to their origin and topics; the server stops delivering when it
  expires, and a renewal that loses a topic stops it at once. The
  application publishes over a private side, every request signed. The
  server handles `SIGTERM` gracefully with `ext-pcntl`, and past 1000
  connections needs `ext-ev` or `ext-event`. Copy-ready proxy and process
  files for nginx, Apache, Caddy, Traefik, HAProxy, systemd, Supervisor,
  Docker Compose, Kubernetes, the Symfony CLI and Upsun are in
  `docs/deploy/`.
- On the WebSocket hub, pages send their pointer, caret and presence over
  their socket: the hub validates each event as the controller does,
  stamps it with the identity the token signed and relays it at once, with
  no request to the application per move and no wait for one before the
  next. `collaborate.hub.websocket.cursor_events: false` posts them to the
  application instead, which checks each against the page grant.
- `collaborate.hub.websocket`: `public_url`, `path`, `publish_url`,
  `publish_socket`, `listen`, `publish_listen`, `socket_mode`, `secret`,
  `previous_secret` (rotation), `allowed_origins`, `trusted_proxies`,
  `cursor_events`,
  `ping_interval`, the connection, message and buffer limits, and
  `shutdown_timeout`.
- The session endpoint's answer names the page's `transport` (`mercure`
  or `websocket`), which picks the client `hub.js` loads, and
  `cursorEvents`, whether the page sends its cursor events over it.
- `Janalis\Collaborate\Cursor\CursorEvents`: the one shape of a cursor
  notice, which `CursorController` and the WebSocket hub both publish.

### Changed

- `collaborate.hub.name` moves to `collaborate.hub.mercure.name`. The
  former key still works and triggers a deprecation; setting both is an
  error. The `collaborate.hub.name` parameter still holds the name.
- `symfony/mercure` and `symfony/mercure-bundle` are optional (suggested):
  only the Mercure transport, still the default, needs them. Without
  MercureBundle registered, that transport fails at container compilation
  with a message saying what to do. `@microsoft/fetch-event-source` is
  loaded only on pages that stream from Mercure.
- The `janalis_collaborate.hub` alias (the Mercure hub service) is gone:
  the bundle publishes and subscribes through
  `Janalis\Collaborate\Hub\Transport\HubTransportInterface`, and asks
  who listens (`notifications.web_push.skip_online`) through
  `PresenceProbeInterface`, both aliased to the configured transport.
- `HubPublisher::defer()` takes a `Janalis\Collaborate\Hub\Notice` (one
  or more topics and a JSON payload, always private) instead of a
  `Symfony\Component\Mercure\Update`, and the deferred notices of a
  request go to the transport in one call. A host decorating
  `HubPublisher` builds `Notice`s.
- Log messages and errors say "hub" where they said "Mercure".

### Upgrading

- On the Mercure transport, run `composer require symfony/mercure-bundle`
  **before** updating the bundle: it is no longer required, so Composer
  would remove it, and `config/bundles.php`, which still registers
  `MercureBundle`, would fail.
- Move `collaborate.hub.name` to `collaborate.hub.mercure.name`.
- A decorator of the Mercure hub service (`mercure.hub.<name>` or
  `janalis_collaborate.hub`) that the bundle published through decorates
  `Janalis\Collaborate\Hub\Transport\HubTransportInterface` instead,
  whose `publish()` receives the `Notice`s.

## [0.3.4] - 2026-11-07

### Fixed

- With `cursors.silent_alone`, a reader who moved while alone tells where
  they are as soon as a first peer answers their hello: their pointer,
  caret or field showed only with their next move or heartbeat, up to five
  seconds later.

## [0.3.3] - 2026-11-07

### Changed

- Web push runs on `minishlink/web-push` 11, over Symfony's HTTP client
  (PSR-18, through `Psr18Client`): Guzzle is no longer needed, and the
  10-second timeout and the refusal of redirects are the client's options.
  9.x passed `openssl_pkey_derive()` a key length PHP 8.5 deprecates, which
  logged a deprecation at every push. The bundle conflicts with
  `minishlink/web-push` below 11: a host moves with
  `composer require minishlink/web-push:^11.0 nyholm/psr7` (or any other
  PSR-17 implementation).

## [0.3.2] - 2026-11-07

### Changed

- **A push shows in the page only while it has the focus.** The service
  worker posts it to the page of the application that has the focus, and
  shows a system notification whenever none has it, open pages hidden or
  behind another window included (before, any open page took it). The bell
  of a page without the focus no longer says a notification on a device web
  push reaches; it still counts it: the service worker tells every open page
  to ask for its list again, when it shows a push and when a click on one
  reads it, whatever the hub told them.
- `notifications.web_push.skip_online` is off by default: on, it would push
  nothing to a user whose page is open but not looked at.

### Fixed

- Turning web push on for the first time subscribes through the active
  service worker: a worker registered moments before was still installing,
  and the switch stayed off although the subscription was made.

## [0.3.1] - 2026-11-07

### Security

- **Web push posts only to push services.** A signed-in user could save any
  https address as the endpoint of their browser, which the server then
  requested at every notification: an internal service, the metadata of a
  cloud instance. An endpoint is now refused unless it is on one of
  `notifications.web_push.endpoint_hosts` (FCM, Mozilla's, Apple's and
  WNS's push services by default) or under one of their domains, on the
  default port, without credentials; a subscription saved earlier on
  another host is forgotten instead of pushed to. The push client follows
  no redirect and gives up after 10 seconds.

## [0.3.0] - 2026-11-07

### Added

- **Notifications**, off until `notifications` is configured
  ([guide](https://janalis.github.io/collaborate/guide/notifications)):
  - a bell (`collaborate_notifications()`), a page of all notifications and
    a page of the topics a user subscribes to, with their scripts
    (`notifications/bell.js`, `page.js`, `topics.js`) and styles
    (`scss/_notifications.scss`);
  - `Notifier::notify()` / `notifyAll()`, which tell the pages of their reader
    over the stream they already hold;
  - topics: unsubscribed, a user is told nothing of a topic, and a
    mandatory one cannot be left;
  - Messenger: with `notifications.bus`, a message per recipient written once
    whatever its deliveries, and a message per push;
  - web push: a system notification only when no page of the application is
    open, written in the language of its reader, and `collaborate:push:setup`,
    which makes the VAPID keys and writes them into `.env.local` or the
    secrets vault (`--check` checks them).
- A **bare page grant**, which a page in no place, or a user who may be
  notified but not collaborate, is given while notifications are on: its
  stream carries their notifications alone. A
  `notifications.stream_guard` (`StreamGuardInterface`) withholds it where
  the host has no hub to stream on.

### Changed

- What a console command or a Messenger worker defers to the hub is
  published once the command or the message is done.
- `PageGrant::topic()` and `Admission::$topic` may be `null` (a bare grant);
  cursor events refuse such a grant.

## [0.2.4] - 2026-11-05

### Changed

- The state bar offers **Save** while the draft holds unsaved changes. It
  submits the form through its usual path, with the button that keeps the
  editor on the page: one marked `data-collaborate-submitter`, else
  EasyAdmin's `saveAndContinue`, else its `saveAndReturn`, else the first. Before this, the bar's only
  button was Discard, and editors working alone took it for the way to deal
  with "unsaved changes", which erased their work.
- **Discard changes** (formerly *Discard shared draft*) comes after Save and
  is styled as a secondary link. It is hidden, not just disabled, in the
  states it cannot act from, the saved state included. Its dialog says that
  the changes are erased and that Save keeps them.
- The messages say what the editor can do: "All changes saved.", "Unsaved
  changes, kept automatically. Click Save to record them.". The new
  translation keys are `save`, and the reworded `saved`, `savedBy`, `draft`,
  `discard` and `confirmDiscard*`; hosts that override these strings need
  the new source keys.

### Fixed

- A save in a non-default locale checkpoints the value each translated field
  holds once the record is persisted, as for every other field, where it
  checkpointed the submitted value. When the save stores a value of its own
  (a slug its listener derives from the new name), the draft and the record
  now agree instead of showing a conflict on the next page.

### Deprecated

- `FieldKeyResolverInterface::savedElsewhere()` is no longer called; it is
  removed in 0.3.

## [0.2.3] - 2026-11-05

### Fixed

- The chips of the presence menu's button are apart in its text, as they are
  drawn: run together, the initials read as one word (`ÉB`), which the
  button's name (`É B: …`) did not hold.

## [0.2.2] - 2026-11-05

### Fixed

- The button of `presence: menu` is named after what it shows (the initials,
  the count of the others, for the stack the window shows) then the peers'
  names, where it was named after the names alone: speech control finds it by
  the text it reads (WCAG 2.5.3 Label in Name, which axe-core 4.14 checks).

## [0.2.1] - 2026-11-05

### Changed

- Allows `symfony/mercure-bundle` 0.7 and `symfony/mercure` 0.10. MercureBundle
  0.7 clears the subscriber cookie of every hub on logout, unless a host sets
  `clear_cookie_on_logout: false`.

## [0.2.0] - 2026-11-03

### Added

- Shared drafts and field marks work with every stock Symfony form theme
  (`form_div_layout`, `form_table_layout`, Bootstrap 3/4/5, Foundation 5/6,
  Tailwind 2, daisyUI 5), not only with `.form-group` rows and EasyAdmin's
  collection markup. A shared form marks its rows (`data-collaborate-row`),
  its collections' widgets (`data-collaborate-entries`,
  `data-collaborate-placeholder`) and their entries
  (`data-collaborate-entry`); EasyAdmin's markup is still read.

## [0.1.2] - 2026-11-03

### Fixed

- On MySQL, which returns JSON objects with their keys sorted, a saved value
  holding an object no longer reads as changed: Save no longer refuses it as
  changed outside the draft, Join reports no conflict for it, a Save records
  no needless batch and Replay recognises the page's digest. MySQL also runs
  in CI.
- The journal's size counts the batches as stored, with their revision and
  author, on MariaDB and MySQL alike, so a draft can no longer pass
  `max_draft_bytes` and a checkpoint finds the size the updates added up to.
- Field states are written with `REPLACE`, not MySQL's deprecated `VALUES()`.
- Join builds the page's view once it has released the draft: decoding a
  long journal no longer holds off the draft's appends past their wait (503).
- `DraftJournal::saved()` and `created()` take the draft's lock unless their
  caller holds it.
- Saved-view refresh follows saves again once a refused page enters another
  place (`collaborate:enter`), and keeps the view of the address the page has
  when it refreshes, after a `history.pushState`.
- Cursors stopped on a layer start again on it, and leave it as they found it.
- A draft session whose form a host removed stops: its replays, listeners and
  hub membership no longer outlive the form, which starts a new session if
  it comes back.
- A peer's event redraws that peer alone: its pointer is measured in the next
  frame rather than as the event comes, the markers and the popup line are
  drawn again only once a peer changes record, popup, name or colour, and a
  caret that did not move is not measured. A frame measures every pointer
  and record before it draws any, looks each region, path and record up once,
  and the layer's announcements and popup lines no longer draw the page again.

### Upgrading

- `collaborate_draft` has an index on `updated_at`, which the purge reads:
  generate a migration (`doctrine:migrations:diff`) or add
  `CREATE INDEX collaborate_draft_updated_at ON collaborate_draft (updated_at)`.

## [0.1.1] - 2026-11-02

### Added

- `cursors.places`: a `PlaceProviderInterface` names a page's room and is
  asked again at every hub request, so a place the user lost is refused
  before the grant expires.
- Host options describing pages other than EasyAdmin's: `regions`,
  `key_attribute` and `key_scope` (a record placed in whatever element shows
  it), `anchor_attributes`, `anchor_classes`, `caret_regions`,
  `ignored_parameters`.
- `cursors.popups`: the popup of a record a peer has open, and a status
  under its title saying who else has it open.
- `markers`, `edges`, `idle`, `top_layer`, `presence: menu` (find a peer,
  hide pointers), `distinct_colors`, `silent_alone` and `share_stream`.
- `enter(grant)`, `cursorsFor()` and the `collaborate:enter` event: a page
  that replaces its content enters another place without loading.
- `_layer.scss`, the cursor styles as a module that needs no framework;
  `_cursors.scss` loads it.
- A tab sends less often past three peers.

### Fixed

- A page that sent every edit reloads on its own when a compaction replaces
  its generation before it heard of the last Save, instead of stopping in
  *Reset*: compactions record the generations they replaced, and views answer
  them as `rebasedFrom`.
- Packages leave out the tests, documentation sources and tooling.

### Documentation

- Discard resets fields to the values the draft last saved and never reads
  the record; the review of a record saved elsewhere stays open until **Use
  saved record**.
- Pages without EasyAdmin render each form row inside a `form-group`
  element, which field marks outline.

## [0.1.0] - 2026-11-02

### Added

- Shared drafts of Symfony forms: editors of the same record, or of the same
  new-record page through its invitation link, share one durable draft of
  its text, rich-text, choice and collection fields. A journal on MariaDB or
  MySQL orders every change under a per-draft named lock; pages replay it
  over CSRF-protected requests that recheck the user's signed field grant.
- A state bar above each shared form (saved, unsaved, synchronizing,
  interrupted, changed, in conflict, reset, created, refused, full, expired,
  incompatible, unavailable), Discard with confirmation, an invitation link
  for new records, and a review of the differences with a record saved
  elsewhere, where editors keep the draft or use the saved record.
- Save through the form's own validation and persistence, holding the
  draft's lock from its revision check to the response; a save overtaken by
  a peer's edit or by another save returns to the form with a warning.
- A CKEditor 5 plugin, `Collaborate`, that shares the editor's model
  operations and lets CKEditor transform concurrent ones, undo included, and
  keeps a Markdown source mode in step; `sessionFor()`, `editorConfiguration()`,
  `editorReady()`, `editorFailed()` and `addRowInitializer()` for the host's
  editors and collection widgets.
- Shared cursors and presence on any page with the collaboration layer:
  peers' pointers with their platform's shapes, carets and selections in
  text fields and rich text, the field each peer is in, and header avatars
  with a `+N` counter.
- Saved-list and saved-detail refresh after writes elsewhere, limited to the
  pages whose entity the write can alter.
- One Mercure subscription per page for all of the above, with a subscriber
  JWT minted for the topics the page's signed grants admit, renewed in the
  background.
- An EasyAdmin adapter: edit and new CRUD pages share drafts, saves go
  through EasyAdmin's persistence, and index and detail pages refresh.
- Per-locale draft fields for Gedmo translatable properties.
- `collaborate:purge`, which deletes idle drafts.
- Extension points: `CollaboratorProviderInterface` (who a user is),
  `DraftAccessCheckerInterface` (what they may edit) and
  `FormContextInterface` (which record a page edits).
- English and French translations.

[Unreleased]: https://github.com/janalis/collaborate/compare/v0.8.0...HEAD
[0.8.0]: https://github.com/janalis/collaborate/compare/v0.7.4...v0.8.0
[0.7.4]: https://github.com/janalis/collaborate/compare/v0.7.3...v0.7.4
[0.7.3]: https://github.com/janalis/collaborate/compare/v0.7.2...v0.7.3
[0.7.2]: https://github.com/janalis/collaborate/compare/v0.7.1...v0.7.2
[0.7.1]: https://github.com/janalis/collaborate/compare/v0.7.0...v0.7.1
[0.7.0]: https://github.com/janalis/collaborate/compare/v0.6.2...v0.7.0
[0.6.2]: https://github.com/janalis/collaborate/compare/v0.6.1...v0.6.2
[0.6.1]: https://github.com/janalis/collaborate/compare/v0.6.0...v0.6.1
[0.6.0]: https://github.com/janalis/collaborate/compare/v0.5.2...v0.6.0
[0.5.2]: https://github.com/janalis/collaborate/compare/v0.5.1...v0.5.2
[0.5.1]: https://github.com/janalis/collaborate/compare/v0.5.0...v0.5.1
[0.5.0]: https://github.com/janalis/collaborate/compare/v0.4.1...v0.5.0
[0.4.1]: https://github.com/janalis/collaborate/compare/v0.4.0...v0.4.1
[0.4.0]: https://github.com/janalis/collaborate/compare/v0.3.4...v0.4.0
[0.3.4]: https://github.com/janalis/collaborate/compare/v0.3.3...v0.3.4
[0.3.3]: https://github.com/janalis/collaborate/compare/v0.3.2...v0.3.3
[0.3.2]: https://github.com/janalis/collaborate/compare/v0.3.1...v0.3.2
[0.3.1]: https://github.com/janalis/collaborate/compare/v0.3.0...v0.3.1
[0.3.0]: https://github.com/janalis/collaborate/compare/v0.2.4...v0.3.0
[0.2.4]: https://github.com/janalis/collaborate/compare/v0.2.3...v0.2.4
[0.2.3]: https://github.com/janalis/collaborate/compare/v0.2.2...v0.2.3
[0.2.2]: https://github.com/janalis/collaborate/compare/v0.2.1...v0.2.2
[0.2.1]: https://github.com/janalis/collaborate/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/janalis/collaborate/compare/v0.1.2...v0.2.0
[0.1.2]: https://github.com/janalis/collaborate/compare/v0.1.1...v0.1.2
[0.1.1]: https://github.com/janalis/collaborate/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/janalis/collaborate/releases/tag/v0.1.0
