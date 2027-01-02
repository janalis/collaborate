import { resetBridges } from '../../../assets/bridge.js';
import { DRUPAL } from '../../../assets/bridges/drupal.js';
import { EASYADMIN } from '../../../assets/bridges/easyadmin.js';

afterAll(() => resetBridges());

afterEach(() => {
  document.body.className = '';
  delete document.body.dataset.collaboratePage;
  document.body.innerHTML = '';
});

// The regions of src/Bridge/Bridge.php, which the server validates a pointer's region against.
describe('regions', () => {
  it("are EasyAdmin's layout", () => {
    expect(EASYADMIN.regions).toEqual({
      modal: '.modal.show',
      header: '.content-top',
      'mobile-header': '.responsive-header',
      sidebar: '.ea-sidebar, .sidebar',
      content: '.content-wrapper',
      body: 'body',
    });
  });

  it("are Claro's and Gin's", () => {
    expect(DRUPAL.regions).toEqual({
      modal: '.ui-dialog',
      header: '#toolbar-bar, .gin-secondary-toolbar, .region-header',
      sidebar: '.layout-region--secondary, .gin-sidebar',
      content: '.region-content, .layout-region--main, main',
      body: 'body',
    });
  });
});

describe('EasyAdmin', () => {
  it('reads the page from its body class, the marked page first', () => {
    document.body.className = 'ea ea-index ea-index-Article';
    expect(EASYADMIN.page(document.body)).toEqual({ entity: 'Article', kind: 'index' });
    document.body.className = 'ea ea-detail';
    expect(EASYADMIN.page(document.body)).toEqual({ entity: null, kind: 'detail' });
    document.body.className = 'ea ea-dashboard';
    expect(EASYADMIN.page(document.body)).toBeNull();
    document.body.dataset.collaboratePage = 'Tag:index';
    expect(EASYADMIN.page(document.body)).toEqual({ entity: 'Tag', kind: 'index' });
  });

  it('reloads an embedded list by its own event and tells the links it binds', () => {
    document.body.innerHTML =
      '<div class="field-embedded-list" data-src="/list"><a data-ea-fragment-bound="1"></a><a></a></div>';
    const list = document.querySelector('.field-embedded-list');
    const reload = vi.fn();
    list.addEventListener('ea.embedded-list.reload', reload);
    EASYADMIN.lists.reload(list);
    expect(reload).toHaveBeenCalledOnce();
    const [bound, plain] = list.querySelectorAll('a');
    expect(EASYADMIN.lists.bound(bound)).toBe(true);
    expect(EASYADMIN.lists.bound(plain)).toBe(false);
  });
});

describe('Drupal', () => {
  it('reads the page the module marks, and has no embedded lists', () => {
    document.body.dataset.collaboratePage = 'node:index';
    expect(DRUPAL.page(document.body)).toEqual({ entity: 'node', kind: 'index' });
    expect(DRUPAL.lists).toBeNull();
    expect(DRUPAL.collections.changed).toEqual(['collaborate:rows-changed']);
  });
});

describe("Drupal's formatted texts", () => {
  const kept = (html, key = 'basic:body[0][value]', name = 'body[0][value]') => {
    document.body.innerHTML = `<form>${html}</form>`;
    return DRUPAL.kept(document.querySelector(`[name="${name}"]`), key, name);
  };
  const select = (format) =>
    `<select name="body[0][format]"><option value="basic"></option><option value="full"${format === 'full' ? ' selected' : ''}></option></select>`;

  test.each([
    ['in the field’s format', `<textarea name="body[0][value]"></textarea>${select('basic')}`, false],
    ['in another', `<textarea name="body[0][value]"></textarea>${select('full')}`, true],
    [
      'whose editor is the field’s still, Drupal asking before it changes',
      `<textarea name="body[0][value]" data-editor-active-text-format="basic"></textarea>${select('full')}`,
      true,
    ],
    [
      'whose choice is the field’s, its editor another’s',
      `<textarea name="body[0][value]" data-editor-active-text-format="full"></textarea>${select('basic')}`,
      true,
    ],
    [
      'whose editor is another’s',
      `<textarea name="body[0][value]" data-editor-active-text-format="full"></textarea>${select('full')}`,
      true,
    ],
    [
      'switched before its form was shown again',
      `<textarea name="body[0][value]" data-collaborate-kept></textarea>${select('basic')}`,
      true,
    ],
    ['of the one format there is', '<textarea name="body[0][value]"></textarea>', false],
  ])('one %s', (_, html, expected) => {
    expect(kept(html)).toBe(expected);
  });

  test('a summary is in its text’s format', () => {
    const html = `<textarea name="body[0][summary]"></textarea><textarea name="body[0][value]"></textarea>${select('full')}`;
    expect(kept(html, 'basic:body[0][summary]', 'body[0][summary]')).toBe(true);
    expect(kept(html, 'full:body[0][summary]', 'body[0][summary]')).toBe(false);
  });

  test('a summary whose text is not in the form is in the format chosen', () => {
    const html = `<textarea name="body[0][summary]"></textarea>${select('full')}`;
    expect(kept(html, 'basic:body[0][summary]', 'body[0][summary]')).toBe(true);
  });

  test('any other field is the draft’s', () => {
    expect(kept('<input name="title[0][value]">', 'title[0][value]', 'title[0][value]')).toBe(false);
    expect(DRUPAL.kept(document.createElement('div'), 'basic:body[0][value]', 'body[0][value]')).toBe(false);
  });
});
