import { article, drush, expect, test } from './lib/drupal.js';

// Two editors of a text whose formats are not the same: Drupal filters a text as it goes from one to another, and
// what one of them wrote in a filtered format must not reach one that filters nothing by way of the draft.
const SCRIPT = '<p>Hello world</p><p><img src="x" alt="x" onerror="window.executed = true"></p>';

const saved = (id) =>
  JSON.parse(
    drush(`\\Drupal::entityTypeManager()->getStorage('node')->resetCache();
      $body = \\Drupal\\node\\Entity\\Node::load(${id})->get('body'); echo json_encode([$body->format, $body->value]);`)
  );
const executed = (editor) => editor.page.evaluate(() => window.executed === true);
const format = (editor) => editor.form.locator('[name="body[0][format]"]');
const switchTo = async (editor, name) => {
  await format(editor).selectOption(name);
  // Drupal asks first when the format's filters would change the text.
  const confirm = editor.page.locator('.ui-dialog button', { hasText: 'Continue' });
  await confirm.click({ timeout: 3000 }).catch(() => {});
  await expect(editor.form.locator('[name="body[0][value]"]')).toHaveAttribute('data-editor-active-text-format', name);
  await expect(editor.body).toBeVisible();
};

test.describe('a text whose editors have different formats', () => {
  test('takes its new format and filtered content from no colleague', async ({ editor }) => {
    const id = article('Switched', SCRIPT);
    const alice = await editor('alice');
    const dora = await editor('dora');
    await alice.edit(id);
    await dora.edit(id);

    await switchTo(dora, 'full_html');
    await expect(dora.body).toContainText('Hello world');
    // What alice writes in hers, and the draft's text with its script, stay out of dora's.
    await alice.body.click();
    await alice.page.keyboard.press('ControlOrMeta+Home');
    await alice.page.keyboard.type('Alice: ');
    await alice.title.fill('Renamed by Alice');
    await expect(dora.title).toHaveValue('Renamed by Alice');
    await expect(dora.body).not.toContainText('Alice');
    await expect(format(alice)).toHaveValue('basic_html');
    expect(await executed(dora)).toBe(false);

    await dora.save(id);
    const [stored, value] = saved(id);
    expect(stored).toBe('full_html');
    expect(value).toContain('Hello world');
    expect(value).not.toContain('onerror');
    expect(value).not.toContain('Alice');
    // The page saved, and the form opened anew: nothing of the draft's former text is put back.
    expect(await executed(dora)).toBe(false);
    await dora.edit(id);
    await expect(dora.body).toContainText('Hello world');
    await expect(dora.body).not.toContainText('Alice');
    expect(await executed(dora)).toBe(false);
  });

  test('has its format changed by no request of a colleague', async ({ editor }) => {
    const id = article('Forged', SCRIPT);
    // Of two formats, neither dora's.
    const carol = await editor('carol');
    const dora = await editor('dora');
    await carol.edit(id);
    await dora.edit(id);

    const answers = await carol.page.evaluate(async () => {
      const { grant, url, csrf } = JSON.parse(document.querySelector('form[data-collaborate]').dataset.collaborate);
      const send = (action, body) =>
        fetch(url.replace('__action__', action), {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
          body: JSON.stringify({ grant, ...body }),
        });
      const joined = await (await send('join', {})).json();
      const append = async (field, kind, edit) =>
        (
          await send('append', {
            id: '0123456789abcdef0123456789abcdef',
            field,
            kind,
            generation: joined.generation,
            seen: joined.revision,
            version: 0,
            ...edit,
          })
        ).status;

      return {
        title: joined.fields['title[0][value]']?.type,
        statuses: [
          await append('body[0][format]', 'value', { value: 'full_html' }),
          await append('basic_html:body[0][format]', 'value', { value: 'full_html' }),
          await append('full_html:body[0][value]', 'operations', { operations: [] }),
        ],
      };
    });
    expect(answers).toEqual({ title: 'text', statuses: [400, 400, 400] });

    await carol.title.fill('Seen by Dora');
    await expect(dora.title).toHaveValue('Seen by Dora');
    await expect(format(dora)).toHaveValue('basic_html');
    await dora.save(id);
    expect(saved(id)[0]).toBe('basic_html');
    expect(await executed(dora)).toBe(false);
  });
});
