import { articleWithParts, expect, savedCodes, savedParts, test } from './lib/drupal.js';

// Paragraphs, shared as a collection's items: each paragraph's subform follows the draft, a paragraph one editor
// adds is added to the other's page, of its type, and one removed is removed there.
test.describe("an article's paragraphs edited by two editors", () => {
  test("carries an edit in a paragraph's subform", async ({ editor }) => {
    const id = articleWithParts('Parts', [
      ['text', 'Opening'],
      ['quote', 'Said'],
    ]);
    const alice = await editor('alice');
    const bob = await editor('bob');
    await alice.edit(id);
    await bob.edit(id);
    await expect(alice.parts).toHaveCount(2);
    await alice.part(1).fill('Said by Alice');
    await expect(bob.part(1)).toHaveValue('Said by Alice');
    await bob.save(id);
    await expect
      .poll(() => savedParts(id))
      .toEqual([
        ['text', 'Opening'],
        ['quote', 'Said by Alice'],
      ]);
  });

  test('adds a paragraph of its type to the other page, and saves it', async ({ editor }) => {
    const id = articleWithParts('More parts', [['text', 'Opening']]);
    const alice = await editor('alice');
    const bob = await editor('bob');
    await alice.edit(id);
    await bob.edit(id);
    await alice.page.locator('[name="field_parts_quote_add_more"]').click();
    await expect(alice.parts).toHaveCount(2);
    await expect(bob.parts).toHaveCount(2);
    await expect(bob.parts.nth(1).locator('[name$="[field_quote][0][value]"]')).toBeVisible();
    await alice.part(1).fill('Closing words');
    await expect(bob.part(1)).toHaveValue('Closing words');
    await bob.part(0).fill('Opening by Bob');
    await expect(alice.part(0)).toHaveValue('Opening by Bob');
    await alice.save(id);
    await expect
      .poll(() => savedParts(id))
      .toEqual([
        ['text', 'Opening by Bob'],
        ['quote', 'Closing words'],
      ]);

    // His page was opened before the paragraph was: Drupal refuses it, and the paragraph is saved once.
    await expect(bob.bar).toContainText('All changes saved by alice.');
    await bob.title.fill('Titled by Bob');
    await expect(bob.bar).toContainText('Unsaved changes');
    await bob.page.locator('[data-collaborate-bar] [data-collaborate-save]').click();
    await expect(bob.page.locator('body')).toContainText('modified by another user');
    expect(savedParts(id)).toHaveLength(2);

    // Opened again, it has the draft's unsaved title, and saves it.
    await bob.page.goto(`/node/${id}/edit`);
    await expect(bob.title).toHaveValue('Titled by Bob');
    await bob.save(id);
    expect(savedParts(id)).toHaveLength(2);
  });

  // Drupal renders no table body in a field without an item: the one added brings it.
  test('adds the first paragraph of an empty field to the other page, and saves it', async ({ editor }) => {
    const id = articleWithParts('First part', []);
    const alice = await editor('alice');
    const bob = await editor('bob');
    await alice.edit(id);
    await bob.edit(id);
    await expect(bob.form.locator('[data-collaborate-collection="field_parts"] tbody')).toHaveCount(0);
    await alice.page.locator('[name="field_parts_quote_add_more"]').click();
    await expect(alice.parts).toHaveCount(1);
    await expect(bob.parts).toHaveCount(1);
    await alice.part(0).fill('The first');
    await expect(bob.part(0)).toHaveValue('The first');
    await bob.save(id);
    await expect.poll(() => savedParts(id)).toEqual([['quote', 'The first']]);
  });

  test('removes a paragraph on the other page, and saves without it', async ({ editor }) => {
    const id = articleWithParts('Fewer parts', [
      ['text', 'Opening'],
      ['quote', 'Said'],
    ]);
    const alice = await editor('alice');
    const bob = await editor('bob');
    await alice.edit(id);
    await bob.edit(id);
    // Remove is among the paragraph's actions, behind its toggle.
    await bob.parts.nth(0).locator('.paragraphs-dropdown-toggle').click();
    await bob.parts.nth(0).locator('input[type="submit"][value="Remove"]').click();
    await expect(bob.parts).toHaveCount(1);
    await expect(alice.parts).toHaveCount(1);
    await expect(alice.part(0)).toHaveValue('Said');
    await alice.save(id);
    await expect.poll(() => savedParts(id)).toEqual([['quote', 'Said']]);
  });

  test('keeps a list of a sensitive name to its page, and saves it', async ({ editor }) => {
    const id = articleWithParts('An account', [['account', 'Login']]);
    const alice = await editor('alice');
    const bob = await editor('bob');
    await alice.edit(id);
    await bob.edit(id);
    const text = '[name$="[field_account][0][value]"]';
    const codes = '[name*="[backup_codes]"][name$="[value]"]';
    await alice.page.locator(codes).first().fill('Alice only');
    await alice.page.locator(text).fill('Login by Alice');
    await expect(bob.page.locator(text)).toHaveValue('Login by Alice');
    await expect(bob.page.locator(codes).first()).toHaveValue('');
    await expect(alice.bar).toContainText('Unsaved changes');
    await alice.save(id);
    await expect(bob.bar).toContainText('All changes saved by alice.');
    expect(savedCodes(id)).toEqual(['Alice only']);

    // A row Drupal adds to it is the page's own too.
    await alice.edit(id);
    await bob.edit(id);
    await expect(alice.page.locator(codes).first()).toHaveValue('Alice only');
    await alice.page.locator('input[name*="backup_codes"][name$="_add_more"]').click();
    await expect(alice.page.locator(codes)).toHaveCount(3);
    await alice.page.locator(codes).nth(1).fill('Another');
    await alice.page.locator(text).fill('Login again');
    await expect(bob.page.locator(text)).toHaveValue('Login again');
    await expect(bob.page.locator(codes)).toHaveCount(2);
    await alice.save(id);
    expect(savedCodes(id)).toEqual(['Alice only', 'Another']);
  });
});
