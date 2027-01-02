// The module's page script on a shared entity form: Drupal's editors created on the draft, its AJAX rebuilds
// bound again, a typed empty row made an item, and every failure to load leaving the form to Drupal. The bundle's
// modules are replaced: their own tests run them.

/** A session of the draft, as the script reads it. */
function fakeSession(overrides = {}) {
  const session = {
    initialized: true,
    stopped: false,
    editorConfiguration: vi.fn(async () => ({})),
    // Whether the draft follows a field: none, unless a test says.
    follows: vi.fn(async () => false),
    // As the session does: it stops following the draft.
    editorFailed: vi.fn(() => {
      session.stopped = true;
    }),
    initializeControls: vi.fn(),
    reconsider: vi.fn(),
    shares: vi.fn(() => true),
    scanCollections: vi.fn(),
    ...overrides,
  };
  return session;
}

/** The session's handle of one editor of the field: a failure stops the draft, as the session's does. */
const handle = (session) => ({
  getSession: () => session,
  field: 'body',
  current: vi.fn(() => true),
  ready: vi.fn(),
  failed: vi.fn(() => session.editorFailed()),
  release: vi.fn(),
});

/** A session whose draft follows the field in an editor: a handle per editor asked for, kept in `handles`. */
function followed(configuration = {}) {
  const session = fakeSession({
    handles: [],
    editorConfiguration: vi.fn(async () => {
      const collaborate = handle(session);
      session.handles.push(collaborate);
      return { collaborate, ...configuration };
    }),
  });
  return session;
}

/** A session whose editor configurations are answered when the test says, each with its own handle. */
function answered() {
  const session = fakeSession({
    handles: [],
    answers: [],
    editorConfiguration: vi.fn(
      () =>
        new Promise((resolve) => {
          session.answers.push((follow = true) => {
            const collaborate = follow ? handle(session) : undefined;
            if (collaborate) session.handles.push(collaborate);
            resolve(collaborate ? { collaborate } : {});
          });
        })
    ),
  });
  return session;
}

let errors;
let attach;
let detach;

/**
 * The page script, evaluated on the page each test sets.
 *
 * @param {{ session?: object | null, drafts?: boolean, plugin?: boolean, drupal?: boolean, others?: object }} [options]
 */
async function load({ session = fakeSession(), drafts = true, plugin = true, drupal = true, others = {} } = {}) {
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  vi.doMock('@janalis/collaborate/draft/session.js', () => {
    if (!drafts) throw new Error('No drafts.');
    return { sessionFor: vi.fn(() => session) };
  });
  vi.doMock('@janalis/collaborate/ckeditor5/collaborate.js', () => {
    if (!plugin) throw new Error('No plugin.');
    return { default: 'CollaboratePlugin' };
  });
  attach = vi.fn();
  detach = vi.fn(() => 'detached');
  if (drupal) globalThis.Drupal = { behaviors: {}, editors: { ckeditor5: { attach, detach }, ...others } };
  await import('../../../drupal/js/collaborate.js');
  return session;
}

/** Drupal's CKEditor 5 build, the plugins of its editors found on it. */
function build() {
  globalThis.CKEditor5 = { dll: vi.fn() };
  return globalThis.CKEditor5;
}

const format = { editorSettings: { plugins: ['basic'], config: { toolbar: [] } } };

beforeEach(() => {
  document.body.innerHTML =
    '<form data-collaborate="{}"><textarea name="body"></textarea><table><tr data-collaborate-pending><td>' +
    '<input name="notes[t0][value]"><input type="checkbox" name="notes[t0][on]"><input type="file" name="f">' +
    '<select multiple name="notes[t0][tags]"><option value="a">A</option><option value="b">B</option></select>' +
    '</td></tr></table></form><textarea name="alone"></textarea>';
  errors = vi.spyOn(console, 'error').mockImplementation(() => {});
});

afterEach(() => {
  vi.resetModules();
  vi.restoreAllMocks();
  delete globalThis.Drupal;
  delete globalThis.CKEditor5;
  delete globalThis.drupalSettings;
});

const body = () => /** @type {HTMLTextAreaElement} */ (document.querySelector('[name="body"]'));

test("a shared field's editor follows the draft, created on its content with the bundle's plugin", async () => {
  const ckeditor = build();
  const session = await load({ session: followed({ initialData: '<p>Shared</p>' }) });

  expect(globalThis.Drupal.editors.ckeditor5.attach(body(), format)).toBe(true);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  expect(body().value).toBe('<p>Shared</p>');
  // The plugin asks the handle whether to follow the draft, and tells it once its editor is ready.
  const { collaborate } = attach.mock.calls[0][1].editorSettings.config;
  expect(attach.mock.calls[0][1].editorSettings).toEqual({
    plugins: ['basic', 'collaborate.Collaborate'],
    config: {
      toolbar: [],
      collaborate: { ...session.handles[0], current: expect.any(Function) },
    },
  });
  expect(collaborate.current()).toBe(true);
  expect(session.handles[0].current).toHaveBeenCalledOnce();
  collaborate.ready();
  expect(session.handles[0].ready).toHaveBeenCalledOnce();
  expect(ckeditor.collaborate).toEqual({ Collaborate: 'CollaboratePlugin' });
  expect(session.editorFailed).not.toHaveBeenCalled();
});

test("without Drupal's editor build, the field takes Drupal's own editor and the form stops following its draft", async () => {
  const session = await load({ session: followed() });

  globalThis.Drupal.editors.ckeditor5.attach(body(), format);

  await vi.waitFor(() => expect(attach).toHaveBeenCalledWith(body(), format));
  expect(session.editorFailed).toHaveBeenCalledOnce();
  // Said once, though the field tried again after the page's first load.
  expect(errors.mock.calls.map(([message]) => message)).toEqual(['Collaborate: the shared editors could not load.']);
});

test("Drupal's editor build arriving after the page loaded serves the next shared field", async () => {
  const session = await load({ session: followed() });
  // A build that comes broken fails, whatever it throws: said.
  const broken = 'A broken build.';
  globalThis.CKEditor5 = {
    get dll() {
      throw broken;
    },
  };
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  expect(errors).toHaveBeenCalledWith('Collaborate: the shared editors could not load.', broken);
  attach.mockClear();
  session.stopped = false;
  const ckeditor = build();

  globalThis.Drupal.editors.ckeditor5.attach(body(), format);

  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  expect(attach.mock.calls[0][1].editorSettings.plugins).toContain('collaborate.Collaborate');
  expect(ckeditor.collaborate.Collaborate).toBe('CollaboratePlugin');
  expect(session.editorFailed).toHaveBeenCalledOnce();
});

test('settings the draft’s editor cannot extend give the field Drupal’s editor, the form released', async () => {
  build();
  const session = await load({ session: followed() });
  const unusual = { editorSettings: {} };
  globalThis.Drupal.editors.ckeditor5.attach(body(), unusual);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledWith(body(), unusual));
  expect(session.editorFailed).toHaveBeenCalledOnce();
  expect(errors).toHaveBeenCalledWith(expect.any(TypeError));
});

test("an attach Drupal replaced meanwhile creates nothing, and gives its editor's wait back", async () => {
  build();
  const session = await load({ session: answered() });
  const ckeditor5 = globalThis.Drupal.editors.ckeditor5;
  ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(session.editorConfiguration).toHaveBeenCalledOnce());
  // The text format switched: Drupal attaches again with the other format.
  const other = { editorSettings: { plugins: [], config: {} } };
  ckeditor5.attach(body(), other);
  await vi.waitFor(() => expect(session.editorConfiguration).toHaveBeenCalledTimes(2));
  for (const answer of session.answers.splice(0)) answer();
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  expect(attach.mock.calls[0][1].editorSettings.plugins).toEqual(['collaborate.Collaborate']);
  // The replaced attach gives its wait back, which the session keeps for the field's next editor.
  const [stale, latest] = session.handles;
  await vi.waitFor(() => expect(stale.release).toHaveBeenCalledOnce());
  expect(latest.release).not.toHaveBeenCalled();

  // An AJAX rebuild removed the field: its attach creates nothing.
  const removed = body();
  ckeditor5.attach(removed, format);
  await vi.waitFor(() => expect(session.editorConfiguration).toHaveBeenCalledTimes(3));
  removed.remove();
  session.answers.shift()();
  await vi.waitFor(() => expect(session.handles[2].release).toHaveBeenCalledOnce());
  // One the draft did not follow had nothing to give back.
  const alone = /** @type {HTMLTextAreaElement} */ (document.querySelector('[name="alone"]'));
  document.querySelector('form').append(alone);
  ckeditor5.attach(alone, format);
  await vi.waitFor(() => expect(session.editorConfiguration).toHaveBeenCalledTimes(4));
  alone.remove();
  session.answers.shift()(false);
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(attach).toHaveBeenCalledOnce();
  expect(errors).not.toHaveBeenCalled();
});

test('an editor whose field is gone gives its wait back when it fails, and stops nothing', async () => {
  build();
  /** @type {(error: Error) => void} */
  let fail;
  const created = new Promise((_resolve, reject) => {
    fail = reject;
  });
  created.catch(() => {});
  globalThis.CKEditor5.editorClassic = { ClassicEditor: { create: vi.fn(() => created) } };
  const session = await load({ session: followed() });
  attach.mockImplementation((element) => globalThis.CKEditor5.editorClassic.ClassicEditor.create(element));
  const removed = body();
  globalThis.Drupal.editors.ckeditor5.attach(removed, format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  // Its entry is removed before its editor settles.
  removed.remove();
  fail(new Error('A plugin failed.'));
  await created.catch(() => {});
  await vi.waitFor(() => expect(session.handles[0].release).toHaveBeenCalledOnce());
  expect(session.handles[0].failed).not.toHaveBeenCalled();
});

test('an editor ready once its field left follows nothing, and gives its wait back', async () => {
  build();
  // A field gone is given back, whatever format it had.
  globalThis.drupalSettings = { editor: { formats: {} } };
  /** @type {() => void} */
  let done;
  const created = new Promise((resolve) => {
    done = resolve;
  });
  globalThis.CKEditor5.editorClassic = { ClassicEditor: { create: vi.fn(() => created) } };
  const session = await load({ session: followed() });
  attach.mockImplementation((element) => globalThis.CKEditor5.editorClassic.ClassicEditor.create(element));
  const removed = body();
  removed.setAttribute('data-editor-active-text-format', 'plain_text');
  globalThis.Drupal.editors.ckeditor5.attach(removed, format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  removed.remove();
  expect(attach.mock.calls[0][1].editorSettings.config.collaborate.current()).toBe(false);
  expect(session.handles[0].current).not.toHaveBeenCalled();
  done();
  await vi.waitFor(() => expect(session.handles[0].release).toHaveBeenCalledOnce());
  expect(session.handles[0].failed).not.toHaveBeenCalled();
  // Given back once, however often it is asked.
  globalThis.Drupal.editors.ckeditor5.detach(removed, format, 'unload');
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(session.handles[0].release).toHaveBeenCalledOnce();
});

test('an editor that finds its field gone gives its wait back, however it was created', async () => {
  build();
  const session = await load({ session: followed() });
  const removed = body();
  globalThis.Drupal.editors.ckeditor5.attach(removed, format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  removed.remove();
  const { collaborate } = attach.mock.calls[0][1].editorSettings.config;
  expect(collaborate.current()).toBe(false);
  expect(collaborate.current()).toBe(false);
  await vi.waitFor(() => expect(session.handles[0].release).toHaveBeenCalledOnce());
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(session.handles[0].release).toHaveBeenCalledOnce();
});

test('a field rebuilt with a format without CKEditor 5 stops the draft; with one, its next editor is awaited', async () => {
  build();
  globalThis.drupalSettings = { editor: { formats: { full: { editor: 'ckeditor5' } } } };
  const session = await load({ session: followed() });
  session.form = document.querySelector('form');
  const ckeditor5 = globalThis.Drupal.editors.ckeditor5;
  /** Drupal's AJAX rebuild of the field: its editor detached, a new textarea of the format in its place. */
  const rebuild = (active) => {
    const old = body();
    ckeditor5.detach(old, format, 'unload');
    const rebuilt = document.createElement('textarea');
    rebuilt.name = 'body';
    rebuilt.setAttribute('data-editor-active-text-format', active);
    old.replaceWith(rebuilt);
  };
  ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  rebuild('full');
  await vi.waitFor(() => expect(session.handles[0].release).toHaveBeenCalledOnce());
  expect(session.handles[0].failed).not.toHaveBeenCalled();
  ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledTimes(2));
  rebuild('plain_text');
  await vi.waitFor(() => expect(session.handles[1].failed).toHaveBeenCalledOnce());
  expect(session.handles[1].release).not.toHaveBeenCalled();
});

test('an editor whose creation fails once it followed the draft stops it: Drupal does not keep that editor', async () => {
  build();
  /** @type {(error: Error) => void} */
  let fail;
  const created = new Promise((_resolve, reject) => {
    fail = reject;
  });
  created.catch(() => {});
  globalThis.CKEditor5.editorClassic = { ClassicEditor: { create: vi.fn(() => created) } };
  const session = await load({ session: followed() });
  attach.mockImplementation(() => globalThis.CKEditor5.editorClassic.ClassicEditor.create(body()));
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  // The plugin followed the draft; a later 'ready' listener throws.
  attach.mock.calls[0][1].editorSettings.config.collaborate.ready();
  fail(new Error('Another plugin failed.'));
  await created.catch(() => {});
  await vi.waitFor(() => expect(session.handles[0].failed).toHaveBeenCalledOnce());
});

test("an attach hears only its field's first creation", async () => {
  build();
  const failed = Promise.reject(new Error('Not this one.'));
  failed.catch(() => {});
  const create = vi.fn((element) =>
    element === body() && create.mock.calls.length === 2 ? Promise.resolve() : failed
  );
  globalThis.CKEditor5.editorClassic = { ClassicEditor: { create } };
  const session = await load({ session: followed() });
  // Drupal's attach creates another field's editor, then this field's, then this field's again: only the second is
  // this attach's.
  attach.mockImplementation((element) => {
    const { ClassicEditor } = globalThis.CKEditor5.editorClassic;
    ClassicEditor.create(document.createElement('textarea')).catch(() => {});
    ClassicEditor.create(element).catch(() => {});
    ClassicEditor.create(element).catch(() => {});
  });
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(create).toHaveBeenCalledTimes(3));
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(session.handles[0].failed).not.toHaveBeenCalled();
});

test("a creation Drupal began is the editor's outcome, whatever Drupal's attach does next or returns", async () => {
  build();
  /** @type {(error: Error) => void} */
  let fail;
  const pending = new Promise((_resolve, reject) => {
    fail = reject;
  });
  pending.catch(() => {});
  // Another script's create returns no promise; Drupal's attach throws once it began creating the editor.
  const create = vi.fn().mockReturnValueOnce(undefined).mockReturnValue(pending);
  globalThis.CKEditor5.editorClassic = { ClassicEditor: { create } };
  const session = await load({ session: followed() });
  attach.mockImplementationOnce((element) => globalThis.CKEditor5.editorClassic.ClassicEditor.create(element));
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  expect(errors).not.toHaveBeenCalled();
  attach.mockImplementationOnce((element) => {
    globalThis.CKEditor5.editorClassic.ClassicEditor.create(element);
    throw new Error('After the creation.');
  });
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(errors).toHaveBeenCalledWith(new Error('After the creation.')));
  expect(session.handles[1].failed).not.toHaveBeenCalled();
  fail(new Error('It failed after all.'));
  await vi.waitFor(() => expect(session.handles[1].failed).toHaveBeenCalledOnce());
});

test("Drupal's other editors stop the draft on a field it follows, which it cannot follow there", async () => {
  const own = vi.fn(() => 'attached');
  const codemirror = { attach: own };
  const session = await load({ session: fakeSession(), others: { codemirror, broken: null } });
  // A field the draft does not follow is the editor's alone.
  globalThis.Drupal.editors.codemirror.attach(body(), {});
  await vi.waitFor(() => expect(session.follows).toHaveBeenCalledWith(body()));
  expect(session.editorFailed).not.toHaveBeenCalled();
  // One it follows stops it.
  session.follows.mockResolvedValue(true);
  expect(globalThis.Drupal.editors.codemirror.attach(body(), {})).toBe('attached');
  expect(own).toHaveBeenCalledWith(body(), {});
  await vi.waitFor(() => expect(session.editorFailed).toHaveBeenCalledOnce());
  // A stopped draft, or a field outside the shared form, is asked nothing more.
  globalThis.Drupal.editors.codemirror.attach(body(), {});
  const alone = /** @type {HTMLTextAreaElement} */ (document.querySelector('[name="alone"]'));
  globalThis.Drupal.editors.codemirror.attach(alone, {});
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(session.follows).toHaveBeenCalledTimes(2);
  // A failure to read the form is said.
  session.stopped = false;
  session.follows.mockRejectedValueOnce(new Error('No join.'));
  globalThis.Drupal.editors.codemirror.attach(body(), {});
  await vi.waitFor(() => expect(errors).toHaveBeenCalledWith(new Error('No join.')));
  const { sessionFor } = await import('@janalis/collaborate/draft/session.js');
  sessionFor.mockImplementationOnce(() => {
    throw new Error('No session.');
  });
  globalThis.Drupal.editors.codemirror.attach(body(), {});
  await vi.waitFor(() => expect(errors).toHaveBeenCalledWith(new Error('No session.')));
  // Without the drafts, nothing to stop.
  errors.mockClear();
  vi.resetModules();
  await load({ drafts: false, others: { codemirror: { attach: own } } });
  globalThis.Drupal.editors.codemirror.attach(body(), {});
  await vi.waitFor(() =>
    expect(errors).toHaveBeenCalledWith('Collaborate: the shared draft could not load.', expect.any(Error))
  );
  // Said once.
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(
    errors.mock.calls.filter(([message]) => message === 'Collaborate: the shared draft could not load.')
  ).toHaveLength(1);
  expect(errors.mock.calls.filter(([message]) => message instanceof Error)).toHaveLength(0);
  // A form without a session either.
  vi.resetModules();
  await load({ session: null, others: { codemirror: { attach: own } } });
  expect(() => globalThis.Drupal.editors.codemirror.attach(body(), {})).not.toThrow();
});

test("Drupal's editor dispatcher watches an editor that came after the page loaded before it attaches it", async () => {
  const session = fakeSession({ follows: vi.fn(async () => true) });
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => session) }));
  // Drupal's dispatcher, as core's: the editor its format names attaches the field.
  /**
   * @param {HTMLTextAreaElement} element
   * @param {{ editor?: string }} format
   */
  const dispatch = vi.fn((element, format) =>
    format.editor ? globalThis.Drupal.editors[format.editor].attach(element, format) : undefined
  );
  globalThis.Drupal = { behaviors: {}, editors: {}, editorAttach: dispatch };
  await import('../../../drupal/js/collaborate.js');
  // A response brings CodeMirror and CKEditor 5; Drupal's editor behavior attaches them before the module's runs.
  const own = vi.fn(() => 'attached');
  const ckeditor = vi.fn(() => true);
  globalThis.Drupal.editors.codemirror = { attach: own };
  globalThis.Drupal.editors.ckeditor5 = { attach: ckeditor, detach: vi.fn() };
  expect(globalThis.Drupal.editorAttach(body(), { editor: 'codemirror' })).toBe('attached');
  expect(own).toHaveBeenCalledWith(body(), { editor: 'codemirror' });
  // Told once, though both the dispatcher and the editor are watched.
  await vi.waitFor(() => expect(session.editorFailed).toHaveBeenCalledOnce());
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(session.follows).toHaveBeenCalledOnce();
  // CKEditor 5 is the module's before Drupal attaches it.
  expect(globalThis.Drupal.editors.ckeditor5.attach).not.toBe(ckeditor);
  // A field outside the shared form, or a format without an editor, says nothing.
  const alone = /** @type {HTMLTextAreaElement} */ (document.querySelector('[name="alone"]'));
  globalThis.Drupal.editorAttach(alone, { editor: 'codemirror' });
  globalThis.Drupal.editorAttach(body(), {});
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(session.follows).toHaveBeenCalledOnce();
});

test("Drupal's editors coming later with an AJAX response are watched, once, as its behaviors run", async () => {
  const session = fakeSession({ follows: vi.fn(async () => true) });
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => session) }));
  globalThis.Drupal = { behaviors: {} };
  await import('../../../drupal/js/collaborate.js');
  // The response brings Drupal's editor dispatcher, CodeMirror and CKEditor 5.
  const own = vi.fn();
  const dispatch = vi.fn();
  const ckeditor = vi.fn();
  globalThis.Drupal.editorAttach = dispatch;
  globalThis.Drupal.editors = { codemirror: { attach: own }, ckeditor5: { attach: ckeditor, detach: vi.fn() } };
  globalThis.Drupal.behaviors.collaborate.attach(document);
  const watching = globalThis.Drupal.editorAttach;
  expect(watching).not.toBe(dispatch);
  expect(globalThis.Drupal.editors.ckeditor5.attach).not.toBe(ckeditor);
  globalThis.Drupal.behaviors.collaborate.attach(document);
  expect(globalThis.Drupal.editorAttach).toBe(watching);
  globalThis.Drupal.editors.codemirror.attach(body(), {});
  expect(own).toHaveBeenCalledOnce();
  await vi.waitFor(() => expect(session.editorFailed).toHaveBeenCalledOnce());
});

test('a shared form that came after the page loaded makes a typed empty row an item too', async () => {
  const form = document.querySelector('form');
  form.remove();
  const session = await load();
  // A dialog brings the shared form; the module's behavior loads its drafts.
  document.body.prepend(form);
  globalThis.Drupal.behaviors.collaborate.attach(form);
  await vi.waitFor(() => expect(session.initializeControls).toHaveBeenCalled());
  document.querySelector('[name="notes[t0][value]"]').dispatchEvent(new Event('input', { bubbles: true }));
  expect(session.scanCollections).toHaveBeenCalledOnce();
});

test("a shared form that comes in a dialog has its CKEditor 5 follow the draft, Drupal's editors watched from the first", async () => {
  build();
  const form = document.querySelector('form');
  form.remove();
  const session = await load({ session: followed() });
  document.body.prepend(form);
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  expect(session.editorConfiguration).toHaveBeenCalledWith(body());
  expect(attach.mock.calls[0][1].editorSettings.plugins).toContain('collaborate.Collaborate');
});

test('an editor the module cannot hook leaves the others hooked, and the module running', async () => {
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  const session = fakeSession({ follows: vi.fn(async () => true) });
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => session) }));
  const own = vi.fn();
  globalThis.Drupal = {
    behaviors: {},
    editors: {
      ckeditor5: Object.freeze({ attach: vi.fn(), detach: vi.fn() }),
      frozen: Object.freeze({ attach: vi.fn() }),
      codemirror: { attach: own },
    },
  };
  await import('../../../drupal/js/collaborate.js');
  expect(errors).toHaveBeenCalledWith(expect.stringContaining('cannot be watched'), expect.any(TypeError));
  expect(globalThis.Drupal.behaviors.collaborate).toBeDefined();
  globalThis.Drupal.editors.codemirror.attach(body(), {});
  expect(own).toHaveBeenCalledOnce();
  await vi.waitFor(() => expect(session.editorFailed).toHaveBeenCalledOnce());
});

test('an editor the module cannot hook, CKEditor 5 included, stops the draft through the dispatcher, said once', async () => {
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  const session = fakeSession({ follows: vi.fn(async () => true) });
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => session) }));
  const frozen = Object.freeze({ attach: vi.fn() });
  const ckeditor5 = Object.freeze({ attach: vi.fn(), detach: vi.fn() });
  const dispatch = vi.fn();
  globalThis.Drupal = { behaviors: {}, editors: { ckeditor5, frozen }, editorAttach: dispatch };
  await import('../../../drupal/js/collaborate.js');
  expect(errors).toHaveBeenCalledTimes(2);
  globalThis.Drupal.behaviors.collaborate.attach(document);
  globalThis.Drupal.editorAttach(body(), { editor: 'frozen' });
  expect(dispatch).toHaveBeenCalledWith(body(), { editor: 'frozen' });
  await vi.waitFor(() => expect(session.editorFailed).toHaveBeenCalled());
  session.stopped = false;
  session.editorFailed.mockClear();
  globalThis.Drupal.editorAttach(body(), { editor: 'ckeditor5' });
  await vi.waitFor(() => expect(session.editorFailed).toHaveBeenCalled());
  // Said once, however often the module looks again.
  expect(errors).toHaveBeenCalledTimes(2);
});

test('the module copes with whatever Drupal gives it: half hookable, put back, not yet an editor, throwing', async () => {
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  const session = fakeSession({ follows: vi.fn(async () => true) });
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => session) }));
  // CKEditor 5 whose attach is read-only: its detach is left as Drupal's.
  const detach = vi.fn();
  const ckeditor5 = { detach };
  Object.defineProperty(ckeditor5, 'attach', { value: vi.fn(), writable: false, enumerable: true });
  // An editor still being set up, without its attach yet.
  const pending = {};
  const dispatch = vi.fn();
  globalThis.Drupal = { behaviors: {}, editors: { ckeditor5, pending }, editorAttach: dispatch };
  await import('../../../drupal/js/collaborate.js');
  expect(ckeditor5.detach).toBe(detach);
  // Not an editor the module failed to hook: nothing stops.
  globalThis.Drupal.editorAttach(body(), { editor: 'pending' });
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(session.editorFailed).not.toHaveBeenCalled();
  // Drupal's dispatcher put back is watched again.
  globalThis.Drupal.editorAttach = dispatch;
  globalThis.Drupal.behaviors.collaborate.attach(document);
  expect(globalThis.Drupal.editorAttach).not.toBe(dispatch);
  // Drupal's editors throwing as they are read: said, Drupal's attach goes on.
  Object.defineProperty(globalThis.Drupal, 'editors', {
    get() {
      throw new Error('Broken.');
    },
  });
  expect(() => globalThis.Drupal.behaviors.collaborate.attach(document)).not.toThrow();
  expect(errors).toHaveBeenCalledWith("Collaborate: Drupal's editors cannot be watched.", new Error('Broken.'));
});

test('whatever Drupal gives it, an editor not watched stops a draft following its field, and Drupal attaches on', async () => {
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  const session = fakeSession({ follows: vi.fn(async () => true) });
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => session) }));
  // CKEditor 5 as a function, an editor whose attach cannot be read, one throwing as it is listed, CodeMirror after.
  const ckAttach = vi.fn();
  const ckeditor5 = Object.assign(() => {}, { attach: ckAttach, detach: vi.fn() });
  const unreadable = {};
  Object.defineProperty(unreadable, 'attach', {
    get() {
      throw new Error('Unreadable.');
    },
  });
  const own = vi.fn();
  const dispatch = vi.fn(() => 'attached');
  const editors = { ckeditor5, unreadable, codemirror: { attach: own } };
  Object.defineProperty(editors, 'listed', {
    get() {
      throw new Error('Listed.');
    },
    enumerable: true,
  });
  globalThis.Drupal = { behaviors: {}, editors, editorAttach: dispatch };
  await import('../../../drupal/js/collaborate.js');
  expect(globalThis.Drupal.editors.codemirror.attach).not.toBe(own);
  expect(globalThis.Drupal.editors.ckeditor5.attach).not.toBe(ckAttach);
  expect(errors).toHaveBeenCalledWith("Collaborate: Drupal's listed editor cannot be watched.", new Error('Listed.'));
  // An editor whose attach cannot be read now may be read by Drupal next: the draft stops, the safe side.
  globalThis.Drupal.editorAttach(body(), { editor: 'unreadable' });
  await vi.waitFor(() => expect(session.editorFailed).toHaveBeenCalledOnce());
  session.stopped = false;
  // An attach replaced after the module wrapped it is wrapped again.
  const replaced = vi.fn();
  globalThis.Drupal.editors.codemirror.attach = replaced;
  globalThis.Drupal.behaviors.collaborate.attach(document);
  expect(globalThis.Drupal.editors.codemirror.attach).not.toBe(replaced);
  // A dispatcher put in the module's place is wrapped again too.
  const around = vi.fn(() => 'around');
  globalThis.Drupal.editorAttach = around;
  globalThis.Drupal.behaviors.collaborate.attach(document);
  expect(globalThis.Drupal.editorAttach).not.toBe(around);
  expect(globalThis.Drupal.editorAttach(body(), {})).toBe('around');
  // Drupal's editors throwing as they are read: Drupal's attach goes on, said.
  Object.defineProperty(globalThis.Drupal, 'editors', {
    get() {
      throw new Error('Broken.');
    },
    configurable: true,
  });
  expect(globalThis.Drupal.editorAttach(body(), { editor: 'codemirror' })).toBe('around');
  expect(() => globalThis.Drupal.behaviors.collaborate.attach(document.querySelector('form'))).not.toThrow();
  Object.defineProperty(globalThis.Drupal, 'editors', { value: editors, configurable: true });
});
test('a CKEditor 5 that cannot be read is said once; one not yet an editor is watched once it is', async () => {
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => null) }));
  const unreadable = {};
  Object.defineProperty(unreadable, 'attach', {
    get() {
      throw new Error('Unreadable.');
    },
  });
  globalThis.Drupal = { behaviors: {}, editors: { ckeditor5: unreadable } };
  await import('../../../drupal/js/collaborate.js');
  globalThis.Drupal.behaviors.collaborate.attach(document);
  expect(errors).toHaveBeenCalledWith("Collaborate: Drupal's CKEditor 5 cannot be watched.", new Error('Unreadable.'));
  expect(errors).toHaveBeenCalledOnce();
  // One registered before its attach is set waits for it.
  const later = {};
  globalThis.Drupal.editors.ckeditor5 = later;
  globalThis.Drupal.behaviors.collaborate.attach(document);
  expect(later).toEqual({});
  const ckAttach = vi.fn();
  later.attach = ckAttach;
  later.detach = vi.fn();
  globalThis.Drupal.behaviors.collaborate.attach(document);
  expect(later.attach).not.toBe(ckAttach);
});
test('a CKEditor 5 half hooked gets its detach back, and is not hooked again', async () => {
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => null) }));
  const detach = vi.fn();
  const ckeditor5 = { detach };
  Object.defineProperty(ckeditor5, 'attach', { value: vi.fn(), writable: false, enumerable: true });
  globalThis.Drupal = { behaviors: {}, editors: { ckeditor5 } };
  await import('../../../drupal/js/collaborate.js');
  expect(ckeditor5.detach).toBe(detach);
  globalThis.Drupal.behaviors.collaborate.attach(document);
  expect(errors).toHaveBeenCalledOnce();
  // One whose detach cannot be put back stays the module's, Drupal's called through it.
  vi.resetModules();
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => null) }));
  let current = detach;
  let writes = 0;
  const stubborn = {};
  Object.defineProperty(stubborn, 'detach', {
    get: () => current,
    set(value) {
      writes += 1;
      if (writes > 1) throw new Error('Once only.');
      current = value;
    },
  });
  Object.defineProperty(stubborn, 'attach', { value: vi.fn(), writable: false, enumerable: true });
  globalThis.Drupal = { behaviors: {}, editors: { ckeditor5: stubborn } };
  await import('../../../drupal/js/collaborate.js');
  expect(stubborn.detach).not.toBe(detach);
  stubborn.detach(body(), format, 'unload');
  expect(detach).toHaveBeenCalledWith(body(), format, 'unload');
});
test('a hook refused once is not tried again, however often the module looks', async () => {
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => null) }));
  let tries = 0;
  /** An object whose attach is read, and refuses to be written, counting the tries. */
  const stubborn = (extra = {}) => {
    const target = { ...extra };
    const attach = vi.fn();
    Object.defineProperty(target, 'attach', {
      get: () => attach,
      set() {
        tries += 1;
        throw new Error('Read-only.');
      },
    });
    return target;
  };
  const unreadable = {};
  Object.defineProperty(unreadable, 'attach', {
    get() {
      throw new Error('Unreadable.');
    },
  });
  const drupal = { behaviors: {}, editors: { ckeditor5: stubborn({ detach: vi.fn() }), codemirror: stubborn() } };
  let dispatch = vi.fn();
  Object.defineProperty(drupal, 'editorAttach', {
    get: () => dispatch,
    set() {
      tries += 1;
      throw new Error('Read-only.');
    },
  });
  globalThis.Drupal = drupal;
  await import('../../../drupal/js/collaborate.js');
  // Each written once, a write refused leaving nothing to undo: CKEditor 5, the dispatcher, CodeMirror.
  const tried = tries;
  expect(tried).toBe(3);
  globalThis.Drupal.behaviors.collaborate.attach(document);
  globalThis.Drupal.behaviors.collaborate.attach(document);
  expect(tries).toBe(tried);
  // A CKEditor 5 that cannot be read is not read again either.
  vi.resetModules();
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => null) }));
  let reads = 0;
  const ckeditor5 = {};
  Object.defineProperty(ckeditor5, 'attach', {
    get() {
      reads += 1;
      throw new Error('Unreadable.');
    },
  });
  globalThis.Drupal = { behaviors: {}, editors: { ckeditor5 } };
  await import('../../../drupal/js/collaborate.js');
  const read = reads;
  globalThis.Drupal.behaviors.collaborate.attach(document);
  expect(reads).toBe(read);
  dispatch = undefined;
});

test("a script chaining around the module's wrappers attaches a field once and tells the draft once", async () => {
  build();
  const session = await load({ session: followed() });
  const ckeditor5 = globalThis.Drupal.editors.ckeditor5;
  // A script wraps the module's CKEditor 5 attach; the module wraps it again on its next look.
  const moduleAttach = ckeditor5.attach;
  ckeditor5.attach = (element, settings) => moduleAttach(element, settings);
  globalThis.Drupal.behaviors.collaborate.attach(document);
  ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(session.editorConfiguration).toHaveBeenCalledOnce();
  expect(attach).toHaveBeenCalledOnce();
  // Its detach too: the draft is given its wait back once.
  ckeditor5.detach(body(), format, 'unload');
  expect(detach).toHaveBeenCalledOnce();
});

test("a script chaining around the module's dispatcher or an editor's wrapper tells the draft once", async () => {
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  const session = fakeSession({ follows: vi.fn(async () => true) });
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => session) }));
  const own = vi.fn();
  /**
   * @param {HTMLTextAreaElement} element
   * @param {{ editor: string }} settings
   */
  const dispatch = (element, settings) => globalThis.Drupal.editors[settings.editor].attach(element, settings);
  globalThis.Drupal = { behaviors: {}, editors: { codemirror: { attach: own } }, editorAttach: dispatch };
  await import('../../../drupal/js/collaborate.js');
  const moduleDispatch = globalThis.Drupal.editorAttach;
  globalThis.Drupal.editorAttach = (element, settings) => moduleDispatch(element, settings);
  const moduleWrapper = globalThis.Drupal.editors.codemirror.attach;
  globalThis.Drupal.editors.codemirror.attach = (element, settings) => moduleWrapper(element, settings);
  globalThis.Drupal.behaviors.collaborate.attach(document);
  globalThis.Drupal.editorAttach(body(), { editor: 'codemirror' });
  expect(own).toHaveBeenCalledOnce();
  await vi.waitFor(() => expect(session.editorFailed).toHaveBeenCalled());
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(session.follows).toHaveBeenCalledOnce();
});

test('a hook the editor ignores, names that throw, and a shared attach are each refused on their own', async () => {
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => null) }));
  const impl = vi.fn();
  // A getter answering a fresh function, a setter keeping its own: no hook, and not tried again.
  const bound = {};
  Object.defineProperty(bound, 'attach', { get: () => impl.bind(bound), set() {} });
  // Two editors of one class: the frozen one refused, the other hooked.
  class Editor {
    attach() {}
  }
  const frozen = Object.freeze(new Editor());
  const writable = new Editor();
  let reads = 0;
  const editors = { bound, frozen, writable };
  Object.defineProperty(editors, 'listed', {
    get() {
      reads += 1;
      throw new Error('Listed.');
    },
    enumerable: true,
  });
  globalThis.Drupal = { behaviors: {}, editors };
  await import('../../../drupal/js/collaborate.js');
  globalThis.Drupal.behaviors.collaborate.attach(document);
  expect(errors).toHaveBeenCalledWith(
    "Collaborate: Drupal's bound editor cannot be watched.",
    new Error("Collaborate: Drupal's bound editor keeps its own attach.")
  );
  expect(Object.hasOwn(writable, 'attach')).toBe(true);
  // A name whose getter throws is read again on each look, a library still loading readable later; said once.
  expect(reads).toBe(2);
  expect(errors.mock.calls.filter(([message]) => message.includes('listed'))).toHaveLength(1);
  expect(errors.mock.calls.filter(([message]) => message.includes('bound'))).toHaveLength(1);
});

test('a CKEditor 5 half hooked gets its detach back as it was: none, its own value, or through its setter', async () => {
  /** @param {object} ckeditor5 */
  const loadWith = async (ckeditor5) => {
    vi.resetModules();
    for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
      vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
    vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => null) }));
    Object.defineProperty(ckeditor5, 'attach', { value: vi.fn(), writable: false, enumerable: true });
    globalThis.Drupal = { behaviors: {}, editors: { ckeditor5 } };
    await import('../../../drupal/js/collaborate.js');
    return ckeditor5;
  };
  expect(Object.hasOwn(await loadWith({}), 'detach')).toBe(false);
  const detach = vi.fn();
  const inherited = await loadWith(Object.create({ detach }));
  expect(Object.hasOwn(inherited, 'detach')).toBe(false);
  const ownValue = await loadWith({ detach });
  expect(Object.getOwnPropertyDescriptor(ownValue, 'detach')).toMatchObject({ value: detach, writable: true });
});

test('a CKEditor 5 or a dispatcher keeping its own is refused; a format naming no editor, or no CKEditor 5, says nothing', async () => {
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  const session = fakeSession({ follows: vi.fn(async () => true) });
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => session) }));
  const keep = vi.fn();
  const ckeditor5 = { detach: vi.fn() };
  Object.defineProperty(ckeditor5, 'attach', { get: () => keep, set() {} });
  const dispatch = vi.fn(() => 'attached');
  const drupal = { behaviors: {}, editors: { ckeditor5 } };
  Object.defineProperty(drupal, 'editorAttach', { get: () => dispatch, set() {} });
  globalThis.Drupal = drupal;
  await import('../../../drupal/js/collaborate.js');
  expect(errors).toHaveBeenCalledWith(
    "Collaborate: Drupal's CKEditor 5 cannot be watched.",
    new Error("Collaborate: Drupal's CKEditor 5 keeps its own attach.")
  );
  expect(errors).toHaveBeenCalledWith(
    "Collaborate: Drupal's editor dispatcher cannot be watched.",
    new Error("Collaborate: Drupal's editor dispatcher keeps its own editorAttach.")
  );
  // A dialog's shared form with formatted text on a page without CKEditor 5 loads no plugin.
  vi.resetModules();
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => session) }));
  const plugin = vi.fn();
  vi.doMock('@janalis/collaborate/ckeditor5/collaborate.js', () => {
    plugin();
    return { default: 'CollaboratePlugin' };
  });
  const missing = vi.fn(() => 'attached');
  globalThis.Drupal = { behaviors: {}, editors: {}, editorAttach: missing };
  await import('../../../drupal/js/collaborate.js');
  const form = document.querySelector('form');
  form.insertAdjacentHTML('beforeend', '<select data-editor-for="edit-body"></select>');
  globalThis.Drupal.behaviors.collaborate.attach(form);
  // A format naming an editor Drupal has not: nothing to stop for.
  expect(globalThis.Drupal.editorAttach(body(), { editor: 'missing' })).toBe('attached');
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(plugin).not.toHaveBeenCalled();
  expect(session.follows).not.toHaveBeenCalled();
});

test('what the review reproduced: told once, put back, read again, refused once per dispatcher', async () => {
  /** @param {object} drupal @param {object} [session] */
  const loadWith = async (drupal, session = fakeSession({ follows: vi.fn(async () => true) })) => {
    vi.resetModules();
    for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
      vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
    vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => session) }));
    globalThis.Drupal = drupal;
    await import('../../../drupal/js/collaborate.js');
    return session;
  };
  // A frozen editor under a dispatcher a script chains around: the draft told once.
  const told = await loadWith({
    behaviors: {},
    editors: { codemirror: Object.freeze({ attach: vi.fn() }) },
    editorAttach: vi.fn(),
  });
  const inner = globalThis.Drupal.editorAttach;
  globalThis.Drupal.editorAttach = (element, settings) => inner(element, settings);
  globalThis.Drupal.behaviors.collaborate.attach(document);
  globalThis.Drupal.editorAttach(body(), { editor: 'codemirror' });
  await vi.waitFor(() => expect(told.editorFailed).toHaveBeenCalled());
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(told.follows).toHaveBeenCalledOnce();
  // A half hooked CKEditor 5 whose detach is an inherited accessor: Drupal's detach put back through it.
  const detach = vi.fn();
  let stored = detach;
  const accessor = Object.create({
    get detach() {
      return stored;
    },
    set detach(value) {
      stored = value;
    },
  });
  Object.defineProperty(accessor, 'attach', { value: vi.fn(), writable: false, enumerable: true });
  await loadWith({ behaviors: {}, editors: { ckeditor5: accessor } });
  expect(stored).toBe(detach);
  // A CKEditor 5 whose getter answers a bound copy of what its setter stored: Drupal's attach put back.
  const original = vi.fn();
  let attachStored = original;
  const bound = { detach: vi.fn() };
  Object.defineProperty(bound, 'attach', {
    get: () => attachStored.bind(bound),
    set(value) {
      attachStored = value;
    },
  });
  await loadWith({ behaviors: {}, editors: { ckeditor5: bound } });
  // What it stores calls Drupal's own again, not the module's.
  attachStored(body(), format);
  expect(original).toHaveBeenCalledWith(body(), format);
  expect(attach).not.toHaveBeenCalled();
  // An editor whose getter throws while its library loads is hooked once it is readable.
  let ready = false;
  const lazyAttach = vi.fn();
  const editors = {};
  Object.defineProperty(editors, 'lazy', {
    get() {
      if (!ready) throw new Error('Loading.');
      return lazy;
    },
    enumerable: true,
  });
  const lazy = { attach: lazyAttach };
  const later = await loadWith({ behaviors: {}, editors });
  ready = true;
  globalThis.Drupal.behaviors.collaborate.attach(document);
  expect(lazy.attach).not.toBe(lazyAttach);
  lazy.attach(body(), {});
  await vi.waitFor(() => expect(later.follows).toHaveBeenCalled());
  // A dispatcher whose getter answers a fresh copy is refused once, not wrapped again on every look.
  let dispatchStored = vi.fn();
  let writes = 0;
  const drupal = { behaviors: {}, editors: {} };
  Object.defineProperty(drupal, 'editorAttach', {
    get: () => dispatchStored.bind(null),
    set(value) {
      writes += 1;
      dispatchStored = value;
    },
  });
  await loadWith(drupal);
  const written = writes;
  globalThis.Drupal.behaviors.collaborate.attach(document);
  globalThis.Drupal.behaviors.collaborate.attach(document);
  expect(writes).toBe(written);
  // What a dispatcher or an editor so stores is Drupal's own again: calling it tells no draft.
  const quiet = fakeSession({ follows: vi.fn(async () => true) });
  let otherStored = vi.fn();
  const other = {};
  Object.defineProperty(other, 'attach', {
    get: () => otherStored.bind(other),
    set(value) {
      otherStored = value;
    },
  });
  let dispatcherStored = vi.fn();
  const storing = { behaviors: {}, editors: { other, frozen: Object.freeze({ attach: vi.fn() }) } };
  Object.defineProperty(storing, 'editorAttach', {
    get: () => dispatcherStored.bind(null),
    set(value) {
      dispatcherStored = value;
    },
  });
  await loadWith(storing, quiet);
  otherStored(body(), {});
  dispatcherStored(body(), { editor: 'frozen' });
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(quiet.follows).not.toHaveBeenCalled();
});

test('a hook undoes only what it wrote, a dispatcher put later is hooked, a nested attach of another field watched', async () => {
  /** @param {object} drupal @param {object} [session] */
  const loadWith = async (drupal, session = fakeSession({ follows: vi.fn(async () => true) })) => {
    vi.resetModules();
    for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
      vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
    vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => session) }));
    globalThis.Drupal = drupal;
    await import('../../../drupal/js/collaborate.js');
    return session;
  };
  // A CKEditor 5 whose descriptors cannot be read: nothing written, its detach left as it is.
  const detach = vi.fn();
  const target = { attach: vi.fn(), detach };
  const proxied = new Proxy(target, {
    getOwnPropertyDescriptor() {
      throw new Error('No descriptors.');
    },
  });
  await loadWith({ behaviors: {}, editors: { ckeditor5: proxied } });
  expect(target.detach).toBe(detach);
  // A detach accessor answering a bound copy of what it stores: Drupal's put back through it.
  let stored = detach;
  const accessor = {};
  Object.defineProperty(accessor, 'detach', {
    get: () => stored.bind(accessor),
    set(value) {
      stored = value;
    },
  });
  Object.defineProperty(accessor, 'attach', { value: vi.fn(), writable: false, enumerable: true });
  await loadWith({ behaviors: {}, editors: { ckeditor5: accessor } });
  stored(body(), format, 'unload');
  expect(detach).toHaveBeenCalledWith(body(), format, 'unload');
  // A dispatcher refused, then a plain one put in its place: that one is hooked.
  const drupal = { behaviors: {}, editors: {} };
  Object.defineProperty(drupal, 'editorAttach', { get: () => vi.fn(), set() {}, configurable: true });
  await loadWith(drupal);
  const plain = vi.fn();
  Object.defineProperty(drupal, 'editorAttach', { value: plain, writable: true, configurable: true });
  drupal.behaviors.collaborate.attach(document);
  expect(drupal.editorAttach).not.toBe(plain);
  // An editor attaching another field inside its own attach (nested behaviors): that field is watched too.
  const nested = document.createElement('textarea');
  nested.name = 'nested';
  document.querySelector('form').append(nested);
  /** @type {any} */
  let dispatching;
  const inner = {
    attach: vi.fn((element) => {
      if (element === body()) dispatching(nested, { editor: 'frozen' });
    }),
  };
  const session = await loadWith({
    behaviors: {},
    editors: { inner, frozen: Object.freeze({ attach: vi.fn() }) },
    editorAttach: (element, settings) => globalThis.Drupal.editors[settings.editor].attach(element, settings),
  });
  dispatching = globalThis.Drupal.editorAttach;
  dispatching(body(), { editor: 'inner' });
  await vi.waitFor(() => expect(session.follows).toHaveBeenCalledWith(nested));
});

test("a dispatcher the module cannot hook leaves Drupal's editors hooked", async () => {
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => null) }));
  const own = vi.fn();
  const drupal = { behaviors: {}, editors: { codemirror: { attach: own } } };
  Object.defineProperty(drupal, 'editorAttach', { value: vi.fn(), writable: false, enumerable: true });
  globalThis.Drupal = drupal;
  await import('../../../drupal/js/collaborate.js');
  expect(errors).toHaveBeenCalledWith(expect.stringContaining('cannot be watched'), expect.any(TypeError));
  expect(globalThis.Drupal.editors.codemirror.attach).not.toBe(own);
});

test("an editor the module cannot watch is still attached by Drupal's dispatcher", async () => {
  const dispatch = vi.fn(() => 'attached');
  globalThis.Drupal = undefined;
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => null) }));
  globalThis.Drupal = { behaviors: {}, editors: {}, editorAttach: dispatch };
  await import('../../../drupal/js/collaborate.js');
  globalThis.Drupal.editors.frozen = Object.freeze({ attach: vi.fn() });
  expect(globalThis.Drupal.editorAttach(body(), { editor: 'frozen' })).toBe('attached');
  expect(errors).toHaveBeenCalledWith(expect.stringContaining('cannot be watched'), expect.any(TypeError));
  // A page whose editors are gone, or a format naming none, is Drupal's to attach.
  delete globalThis.Drupal.editors;
  expect(globalThis.Drupal.editorAttach(body(), {})).toBe('attached');
});

test("a shared form with formatted text that comes in a dialog loads the bundle's plugin beside its draft", async () => {
  const form = document.querySelector('form');
  form.remove();
  await load();
  await new Promise((resolve) => setTimeout(resolve, 0));
  document.body.prepend(form);
  form.insertAdjacentHTML('beforeend', '<select data-editor-for="edit-body"></select>');
  // Drupal's build not there yet: the plugin waits for the next attach.
  globalThis.Drupal.behaviors.collaborate.attach(form);
  await new Promise((resolve) => setTimeout(resolve, 0));
  const ckeditor = build();
  // Without formatted text, nothing to load.
  const select = form.querySelector('[data-editor-for]');
  select.remove();
  globalThis.Drupal.behaviors.collaborate.attach(form);
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(ckeditor.collaborate).toBeUndefined();
  form.append(select);
  globalThis.Drupal.behaviors.collaborate.attach(form);
  await vi.waitFor(() => expect(ckeditor.collaborate?.Collaborate).toBe('CollaboratePlugin'));
});

test('a Drupal page without editors has none to watch', async () => {
  for (const path of ['bridges/drupal.js', 'cursors/cursors.js', 'updates.js'])
    vi.doMock(`@janalis/collaborate/${path}`, () => ({}));
  vi.doMock('@janalis/collaborate/draft/session.js', () => ({ sessionFor: vi.fn(() => null) }));
  globalThis.Drupal = { behaviors: {} };
  await import('../../../drupal/js/collaborate.js');
  expect(globalThis.Drupal.editors).toBeUndefined();
  expect(globalThis.Drupal.behaviors.collaborate).toBeDefined();
});

test("a script wrapping Drupal's watched create again makes no loop", async () => {
  build();
  const create = vi.fn(async () => {});
  globalThis.CKEditor5.editorClassic = { ClassicEditor: { create } };
  await load({ session: followed() });
  attach.mockImplementation((element) => globalThis.CKEditor5.editorClassic.ClassicEditor.create(element));
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  const { ClassicEditor } = globalThis.CKEditor5.editorClassic;
  const watching = ClassicEditor.create;
  ClassicEditor.create = (...args) => watching(...args);
  await ClassicEditor.create(document.createElement('textarea'));
  await watching.call(null, document.createElement('textarea'));
  expect(create.mock.contexts.slice(-2)).toEqual([ClassicEditor, ClassicEditor]);
});

test("Drupal's class, watched, creates as it did: a subclass its own kind, a call without a class Drupal's", async () => {
  build();
  const create = vi.fn(async () => {});
  globalThis.CKEditor5.editorClassic = { ClassicEditor: { create } };
  await load({ session: followed() });
  attach.mockImplementation((element) => globalThis.CKEditor5.editorClassic.ClassicEditor.create(element));
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  const { ClassicEditor } = globalThis.CKEditor5.editorClassic;
  const Sub = Object.create(ClassicEditor);
  await Sub.create(document.createElement('textarea'));
  expect(create.mock.contexts.at(-1)).toBe(Sub);
  const detached = ClassicEditor.create;
  await detached(document.createElement('textarea'));
  expect(create.mock.contexts.at(-1)).toBe(ClassicEditor);
  // A subclass made Drupal's class is not watched twice: its inherited `create` is the watcher already, and a call
  // without a class creates Drupal's class of now.
  globalThis.CKEditor5.editorClassic = { ClassicEditor: Sub };
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledTimes(2));
  expect(Object.hasOwn(Sub, 'create')).toBe(false);
  await detached(document.createElement('textarea'));
  expect(create.mock.contexts.at(-1)).toBe(Sub);
  // Without Drupal's build any more, the class first watched.
  delete globalThis.CKEditor5.editorClassic;
  await detached(document.createElement('textarea'));
  expect(create.mock.contexts.at(-1)).toBe(ClassicEditor);
});

test('an editor created while its attach is current gives nothing back', async () => {
  build();
  globalThis.CKEditor5.editorClassic = { ClassicEditor: { create: vi.fn(async () => {}) } };
  const session = await load({ session: followed() });
  attach.mockImplementation((element) => globalThis.CKEditor5.editorClassic.ClassicEditor.create(element));
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(session.handles[0].release).not.toHaveBeenCalled();
  expect(session.handles[0].failed).not.toHaveBeenCalled();
});

test('a field gone while its editor could not load stops nothing', async () => {
  // Drupal's build is missing: the plugins fail once the field is gone.
  const session = await load({ session: followed() });
  const removed = body();
  globalThis.Drupal.editors.ckeditor5.attach(removed, format);
  removed.remove();
  await vi.waitFor(() => expect(session.handles[0].release).toHaveBeenCalledOnce());
  expect(session.editorFailed).not.toHaveBeenCalled();
  expect(attach).not.toHaveBeenCalled();
});

test("Drupal taking a field's editor off gives its wait back, or stops the draft for a format without an editor", async () => {
  build();
  globalThis.drupalSettings = {
    editor: { formats: { full: { editor: 'ckeditor5' }, code: { editor: 'codemirror' } } },
  };
  const session = await load({ session: answered() });
  const ckeditor5 = globalThis.Drupal.editors.ckeditor5;
  body().setAttribute('data-editor-active-text-format', 'full');
  ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(session.editorConfiguration).toHaveBeenCalledOnce());
  // Drupal reads the editor back into its field: the attach goes on.
  expect(ckeditor5.detach(body(), format, 'serialize')).toBe('detached');
  expect(detach).toHaveBeenCalledWith(body(), format, 'serialize');
  session.answers.shift()();
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  // Drupal takes the editor off for another format with an editor: the session keeps the wait for that one.
  ckeditor5.detach(body(), format, 'unload');
  await vi.waitFor(() => expect(session.handles[0].release).toHaveBeenCalledOnce());
  expect(session.handles[0].failed).not.toHaveBeenCalled();
  // The format switched to one without an editor while the next attach was on its way: the draft cannot follow
  // the field, and no editor is created.
  ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(session.editorConfiguration).toHaveBeenCalledTimes(2));
  ckeditor5.detach(body(), format, 'unload');
  body().setAttribute('data-editor-active-text-format', 'plain_text');
  session.answers.shift()();
  await vi.waitFor(() => expect(session.handles[1].failed).toHaveBeenCalled());
  expect(session.handles[1].release).not.toHaveBeenCalled();
  expect(attach).toHaveBeenCalledOnce();
  // Nor one whose editor is not CKEditor 5.
  session.stopped = false;
  ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(session.editorConfiguration).toHaveBeenCalledTimes(3));
  ckeditor5.detach(body(), format, 'unload');
  body().setAttribute('data-editor-active-text-format', 'code');
  session.answers.shift()();
  await vi.waitFor(() => expect(session.handles[2].failed).toHaveBeenCalled());
  // Without Drupal's format settings, nothing is known to stop for: the wait is given back.
  delete globalThis.drupalSettings;
  session.stopped = false;
  ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(session.editorConfiguration).toHaveBeenCalledTimes(4));
  ckeditor5.detach(body(), format, 'unload');
  session.answers.shift()();
  await vi.waitFor(() => expect(session.handles[3].release).toHaveBeenCalled());
  expect(session.handles[3].failed).not.toHaveBeenCalled();
  // A field outside any form is Drupal's alone.
  const alone = /** @type {HTMLTextAreaElement} */ (document.querySelector('[name="alone"]'));
  ckeditor5.detach(alone, format, 'unload');
  expect(detach).toHaveBeenLastCalledWith(alone, format, 'unload');
});

test('the fields of two shared forms, though named alike, attach apart', async () => {
  build();
  document.body.insertAdjacentHTML('beforeend', '<form data-collaborate="{}"><textarea name="body"></textarea></form>');
  await load({ session: followed() });
  const [one, two] = /** @type {NodeListOf<HTMLTextAreaElement>} */ (document.querySelectorAll('[name="body"]'));
  globalThis.Drupal.editors.ckeditor5.attach(one, format);
  globalThis.Drupal.editors.ckeditor5.attach(two, format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledTimes(2));
  expect(attach.mock.calls.map(([element]) => element)).toEqual([one, two]);
});

test('a plugin that does not load leaves a form whose draft follows no editor following it', async () => {
  build();
  const session = await load({ plugin: false });
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledWith(body(), format));
  expect(session.editorFailed).not.toHaveBeenCalled();

  const input = /** @type {HTMLInputElement} */ (document.querySelector('[name="notes[t0][value]"]'));
  input.dispatchEvent(new Event('input', { bubbles: true }));
  expect(session.scanCollections).toHaveBeenCalledOnce();

  // An editor the draft follows needs it: the form stops following its draft, and its rows with it.
  const editor = await (async () => {
    vi.resetModules();
    return load({ plugin: false, session: followed() });
  })();
  // Its rows follow the draft until the editor fails.
  await vi.waitFor(() => {
    input.dispatchEvent(new Event('input', { bubbles: true }));
    expect(editor.scanCollections).toHaveBeenCalledOnce();
  });
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledWith(body(), format));
  expect(editor.editorFailed).toHaveBeenCalledOnce();
  input.dispatchEvent(new Event('input', { bubbles: true }));
  expect(editor.scanCollections).toHaveBeenCalledOnce();
});

test('without the drafts, every field takes Drupal’s own editor, and the failure is said once', async () => {
  await load({ drafts: false });

  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  globalThis.Drupal.behaviors.collaborate.attach(document.querySelector('form'));

  await vi.waitFor(() => expect(attach).toHaveBeenCalledWith(body(), format));
  expect(
    errors.mock.calls.filter(([message]) => message === 'Collaborate: the shared draft could not load.')
  ).toHaveLength(1);
});

test('a field the draft does not follow takes Drupal’s editor at once, or once its configuration fails', async () => {
  build();
  const session = await load({
    session: fakeSession({ editorConfiguration: vi.fn(async () => Promise.reject(new Error('No grant.'))) }),
  });
  const alone = /** @type {HTMLTextAreaElement} */ (document.querySelector('[name="alone"]'));
  globalThis.Drupal.editors.ckeditor5.attach(alone, format);
  expect(attach).toHaveBeenCalledWith(alone, format);

  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledWith(body(), format));
  expect(session.editorFailed).toHaveBeenCalledOnce();
});

test("an editor Drupal fails to create as it attaches tells its handle; Drupal's class is watched once", async () => {
  build();
  /** @type {Promise<unknown>[]} */
  const creations = [];
  let failure = new Error('A plugin failed.');
  const create = vi.fn(async () => {
    if (failure) throw failure;
  });
  globalThis.CKEditor5.editorClassic = { ClassicEditor: { create } };
  // Drupal's attach creates the field's editor before it returns, and logs a failure.
  /** @param {HTMLTextAreaElement} element */
  const drupal = (element) => {
    const created = globalThis.CKEditor5.editorClassic.ClassicEditor.create(element, {});
    creations.push(created);
    created.catch(() => {});
  };
  /** Its creation settled: the module's handler, chained first, has run. */
  const settled = () => creations.at(-1).catch(() => {});

  const session = await load({ session: followed() });
  attach.mockImplementation(drupal);
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(creations).toHaveLength(1));
  await settled();
  expect(session.handles[0].failed).toHaveBeenCalledOnce();
  expect(session.editorFailed).toHaveBeenCalledOnce();
  expect(create).toHaveBeenCalledWith(body(), {});
  // A creation once that attach returned, or for another field, is Drupal's alone.
  globalThis.CKEditor5.editorClassic.ClassicEditor.create(body()).catch(() => {});
  globalThis.CKEditor5.editorClassic.ClassicEditor.create(document.createElement('textarea')).catch(() => {});
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(session.handles[0].failed).toHaveBeenCalledOnce();
  // Watched once, however many fields attach.
  session.stopped = false;
  const watching = globalThis.CKEditor5.editorClassic.ClassicEditor.create;
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(creations).toHaveLength(2));
  expect(globalThis.CKEditor5.editorClassic.ClassicEditor.create).toBe(watching);

  // A creation that succeeds tells nothing: the plugin does, once the editor is ready.
  failure = null;
  vi.resetModules();
  const created = await load({ session: followed() });
  attach.mockImplementation(drupal);
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(creations).toHaveLength(3));
  await settled();
  expect(created.handles[0].failed).not.toHaveBeenCalled();
});

test('a draft that stopped, before or while its configuration was read, gives the field Drupal’s editor', async () => {
  build();
  const stopped = await load({ session: followed() });
  stopped.stopped = true;
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledWith(body(), format));
  expect(stopped.editorConfiguration).not.toHaveBeenCalled();

  vi.resetModules();
  const meanwhile = await load({
    session: fakeSession({
      editorConfiguration: vi.fn(async () => {
        meanwhile.stopped = true;
        return { collaborate: handle(meanwhile), initialData: '<p>Shared</p>' };
      }),
    }),
  });
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledWith(body(), format));
  expect(body().value).toBe('');
});

test('a field whose session fails to start takes Drupal’s editor, the failure said', async () => {
  build();
  const session = await load();
  const { sessionFor } = await import('@janalis/collaborate/draft/session.js');
  sessionFor.mockImplementationOnce(() => {
    throw new SyntaxError('Malformed configuration.');
  });
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledWith(body(), format));
  expect(errors).toHaveBeenCalledWith(new SyntaxError('Malformed configuration.'));

  // A plain attach that throws is said too.
  attach.mockImplementation(() => {
    throw new Error('No editor.');
  });
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(errors).toHaveBeenCalledWith(new Error('No editor.')));
  expect(session.editorFailed).not.toHaveBeenCalled();
  // And after a session that failed to start.
  sessionFor.mockImplementationOnce(() => {
    throw new SyntaxError('Malformed again.');
  });
  errors.mockClear();
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(errors).toHaveBeenCalledTimes(2));
  expect(errors.mock.calls).toEqual([[new SyntaxError('Malformed again.')], [new Error('No editor.')]]);
});

test('a form without a session gives its field Drupal’s editor', async () => {
  build();
  await load({ session: null });
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledWith(body(), format));
});

test("Drupal's own failure is said, the field attached once and the form released", async () => {
  build();
  const create = vi.fn(async () => {
    throw new Error('No editor.');
  });
  globalThis.CKEditor5.editorClassic = { ClassicEditor: { create } };
  const session = await load({ session: followed() });
  attach.mockImplementation(() => {
    throw new Error('Malformed settings.');
  });

  globalThis.Drupal.editors.ckeditor5.attach(body(), format);

  await vi.waitFor(() => expect(errors).toHaveBeenCalledWith(new Error('Malformed settings.')));
  expect(attach).toHaveBeenCalledOnce();
  expect(session.handles[0].failed).toHaveBeenCalledOnce();
  expect(session.editorFailed).toHaveBeenCalledOnce();
  // That attach awaits no creation any more.
  await globalThis.CKEditor5.editorClassic.ClassicEditor.create(body()).catch(() => {});
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(session.handles[0].failed).toHaveBeenCalledOnce();
});

test("typing in an empty row makes it an item, what was typed kept, a file input's file left alone", async () => {
  const session = await load();
  await vi.waitFor(() => {
    document.querySelector('[name="notes[t0][value]"]').dispatchEvent(new Event('input', { bubbles: true }));
    expect(session.scanCollections).toHaveBeenCalled();
  });
  session.scanCollections.mockClear();
  const row = /** @type {HTMLElement} */ (document.querySelector('tr'));
  const text = /** @type {HTMLInputElement} */ (row.querySelector('[name="notes[t0][value]"]'));
  const box = /** @type {HTMLInputElement} */ (row.querySelector('[type="checkbox"]'));
  const select = /** @type {HTMLSelectElement} */ (row.querySelector('select'));
  // The draft's controls replace what the row shows as they bind.
  session.scanCollections.mockImplementation(() => {
    text.value = '';
    box.checked = false;
    for (const option of select.options) option.selected = false;
  });
  text.value = 'Typed';
  box.checked = true;
  select.options[1].selected = true;

  box.dispatchEvent(new Event('change', { bubbles: true }));

  expect(row.dataset.collaborateTouched).toBe('');
  expect([text.value, box.checked, select.options[0].selected, select.options[1].selected]).toEqual([
    'Typed',
    true,
    false,
    true,
  ]);
});

test('a row outside a pending one, or a session that stopped or never joined, makes no item', async () => {
  const session = await load();
  const scan = session.scanCollections;
  const input = document.querySelector('[name="notes[t0][value]"]');
  await vi.waitFor(() => {
    input.dispatchEvent(new Event('input', { bubbles: true }));
    expect(scan).toHaveBeenCalledOnce();
  });
  document.querySelector('[name="alone"]').dispatchEvent(new Event('input', { bubbles: true }));
  document.dispatchEvent(new Event('input'));
  session.stopped = true;
  input.dispatchEvent(new Event('input', { bubbles: true }));
  session.stopped = false;
  session.initialized = false;
  input.dispatchEvent(new Event('input', { bubbles: true }));
  session.initialized = true;
  session.scanCollections = undefined;
  input.dispatchEvent(new Event('input', { bubbles: true }));
  expect(scan).toHaveBeenCalledOnce();
});

test("Drupal's AJAX rebuild binds the form's controls again, unless its draft stopped", async () => {
  const session = await load();
  const rows = vi.fn();
  document.addEventListener('collaborate:rows-changed', rows);
  const { attach: behavior } = globalThis.Drupal.behaviors.collaborate;

  behavior(document);
  behavior(document.querySelector('[name="alone"]'));
  behavior(document.querySelector('tr'));
  await vi.waitFor(() => expect(rows).toHaveBeenCalledOnce());
  expect(session.initializeControls).toHaveBeenCalledOnce();

  // A draft that stopped, then one not joined yet: answered in order, so once the live rebuild after them is
  // announced, theirs were not.
  const { sessionFor } = await import('@janalis/collaborate/draft/session.js');
  const stopped = fakeSession({ stopped: true });
  const unjoined = fakeSession({ initialized: false });
  sessionFor.mockReturnValueOnce(stopped).mockReturnValueOnce(unjoined);
  behavior(document.body);
  behavior(document.body);
  behavior(document.body);
  await vi.waitFor(() => expect(rows).toHaveBeenCalledTimes(2));
  expect(session.initializeControls).toHaveBeenCalledTimes(2);
  expect(stopped.initializeControls).not.toHaveBeenCalled();
  expect(unjoined.initializeControls).not.toHaveBeenCalled();
  document.removeEventListener('collaborate:rows-changed', rows);
});

test('a page without a shared form or without Drupal loads no draft', async () => {
  document.body.innerHTML = '<div data-collaborate-notifications></div>';
  for (const path of ['bell.js', 'page.js', 'topics.js'])
    vi.doMock(`@janalis/collaborate/notifications/${path}`, () => ({}));
  const imported = vi.fn();
  const session = await load();
  vi.doMock('@janalis/collaborate/draft/session.js', () => {
    imported();
    return { sessionFor: vi.fn(() => session) };
  });
  // Its editors are watched, for a shared form that may come later: a field of no shared form is Drupal's.
  const field = document.createElement('textarea');
  document.body.append(field);
  globalThis.Drupal.editors.ckeditor5.attach(field, format);
  expect(attach).toHaveBeenCalledWith(field, format);
  globalThis.Drupal.behaviors.collaborate.attach(document.body);
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(imported).not.toHaveBeenCalled();

  vi.resetModules();
  delete globalThis.Drupal;
  await load({ drupal: false });
  expect(globalThis.Drupal).toBeUndefined();
  expect(session.initializeControls).not.toHaveBeenCalled();
});

test('a field switched to another format leaves the draft, which goes on', async () => {
  build();
  globalThis.drupalSettings = { editor: { formats: { full: { editor: 'ckeditor5' } } } };
  const session = await load({ session: followed() });
  const ckeditor5 = globalThis.Drupal.editors.ckeditor5;
  ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  // As the session does: the field left has no editor awaited.
  session.reconsider = vi.fn(() => session.handles[0].current.mockReturnValue(false));
  ckeditor5.detach(body(), format, 'unload');
  body().setAttribute('data-editor-active-text-format', 'plain_text');
  await vi.waitFor(() => expect(session.reconsider).toHaveBeenCalledOnce());
  expect(session.handles[0].failed).not.toHaveBeenCalled();
  expect(session.handles[0].release).not.toHaveBeenCalled();
});

test("a format chosen in a select is looked at once Drupal heard it, on a shared form's alone", async () => {
  const session = await load({ session: fakeSession({ reconsider: vi.fn() }) });
  const form = document.querySelector('form');
  const change = (html, parent = form) => {
    parent.insertAdjacentHTML('beforeend', html);
    parent.lastElementChild.dispatchEvent(new Event('change', { bubbles: true }));
  };
  await new Promise((resolve) => setTimeout(resolve, 0));
  change('<select name="body[0][format]"></select>');
  expect(session.reconsider).not.toHaveBeenCalled();
  await vi.waitFor(() => expect(session.reconsider).toHaveBeenCalledOnce());
  change('<select name="other"></select>');
  change('<input name="body[0][format]">');
  change('<select name="alone[format]"></select>', document.body);
  await new Promise((resolve) => setTimeout(resolve, 0));
  expect(session.reconsider).toHaveBeenCalledOnce();
});

test('a format Drupal asks about is looked at once it is confirmed or cancelled', async () => {
  const session = await load({ session: fakeSession() });
  document
    .querySelector('form')
    .insertAdjacentHTML(
      'beforeend',
      '<textarea name="note[0][value]" data-editor-active-text-format="basic"></textarea><select name="note[0][format]"><option value="basic"></option><option value="full"></option></select>'
    );
  const select = document.querySelector('[name="note[0][format]"]');
  const settle = () => new Promise((resolve) => setTimeout(resolve, 0));
  await settle();
  select.value = 'full';
  select.dispatchEvent(new Event('change', { bubbles: true }));
  await settle();
  expect(session.reconsider).not.toHaveBeenCalled();
  select.value = 'basic';
  select.dispatchEvent(new Event('change'));
  await settle();
  expect(session.reconsider).toHaveBeenCalledOnce();
  select.value = 'full';
  document.querySelector('[name="note[0][value]"]').setAttribute('data-editor-active-text-format', 'full');
  select.dispatchEvent(new Event('change', { bubbles: true }));
  await settle();
  expect(session.reconsider).toHaveBeenCalledTimes(2);
});

test("an editor whose text's format changes as it loads gets nothing of the draft", async () => {
  build();
  globalThis.drupalSettings = { editor: { formats: { full: { editor: 'ckeditor5' } } } };
  const session = await load({ session: followed() });
  session.shares = vi.fn(() => false);
  const before = body().value;
  globalThis.Drupal.editors.ckeditor5.attach(body(), format);
  await vi.waitFor(() => expect(attach).toHaveBeenCalledOnce());
  expect(session.shares).toHaveBeenCalledWith(body());
  expect(attach.mock.calls[0][1]).toEqual(format);
  expect(body().value).toBe(before);
});
