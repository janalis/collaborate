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

  // Between a format chosen and its editor there, Drupal asks, filters the text and loads the editor.
  const summary = (editor) => editor.form.locator('[name="body[0][summary]"]');
  const typed = async (editor, text) => {
    const requests = [];
    const note = (request) => {
      if (request.url().endsWith('/append')) requests.push(request.postDataJSON().field);
    };
    editor.page.on('request', note);
    await editor.form.locator('[name="body[0][value]"]').fill(text);
    await editor.title.fill(`${text} title`);
    await expect.poll(() => requests).toContain('title[0][value]');
    editor.page.off('request', note);
    return requests;
  };
  const plain = (title) =>
    Number(
      drush(`$n = \\Drupal\\node\\Entity\\Node::create(['type' => 'article', 'title' => '${title}',
        'body' => ['value' => 'Plain', 'summary' => 'Summary', 'format' => 'plain_text']]); $n->save(); echo $n->id();`)
    );

  test('shares nothing of it while Drupal asks about the format chosen, nor once confirmed', async ({ editor }) => {
    const id = plain('Asked');
    const alice = await editor('alice');
    const dora = await editor('dora');
    await alice.edit(id);
    await dora.edit(id);
    await format(dora).selectOption('full_html');
    const confirm = dora.page.locator('.ui-dialog button', { hasText: 'Continue' });
    // Drupal asks for a format whose editor filters; this one may be attached at once.
    const asked = await confirm.waitFor({ timeout: 3000 }).then(
      () => true,
      () => false
    );
    const script = '<img src="x" alt="x" onerror="window.executed = true">';
    await typed(alice, script);
    await expect(dora.title).toHaveValue(`${script} title`);
    if (asked) await confirm.click();
    await expect(dora.body).toBeVisible();
    await expect(dora.body).toContainText('Plain');
    await expect(dora.body).not.toContainText('onerror');
    await expect(summary(dora)).toHaveValue('Summary');
    expect(await executed(dora)).toBe(false);
    await dora.save(id);
    const [stored, value] = saved(id);
    expect(stored).toBe('full_html');
    expect(value).not.toContain('onerror');
  });

  test('takes nothing while Drupal asks, and stops its draft back in the former format', async ({ editor }) => {
    const id = plain('Cancelled');
    const alice = await editor('alice');
    const dora = await editor('dora');
    await alice.edit(id);
    await dora.edit(id);
    await format(dora).selectOption('basic_html');
    const cancel = dora.page.locator('.ui-dialog button', { hasText: 'Cancel' });
    await expect(cancel).toBeVisible();
    // Nothing arrived meanwhile: cancelled, the text is shared as before.
    await cancel.click();
    await expect(format(dora)).toHaveValue('plain_text');
    expect(await typed(alice, 'Before')).toContain('plain_text:body[0][value]');
    await expect(dora.form.locator('[name="body[0][value]"]')).toHaveValue('Before');

    await format(dora).selectOption('basic_html');
    await expect(cancel).toBeVisible();
    await typed(alice, 'Meanwhile');
    await expect(dora.title).toHaveValue('Meanwhile title');
    await expect(dora.form.locator('[name="body[0][value]"]')).toHaveValue('Before');
    await cancel.click();
    await expect(dora.form).toHaveAttribute('data-collaborate-state', 'unavailable');
    await expect(dora.form.locator('[name="body[0][value]"]')).toHaveValue('Before');
  });

  test('saves a text switched to another format after its form came back with an error', async ({ editor }) => {
    const id = Number(
      drush(`$n = \\Drupal\\node\\Entity\\Node::create(['type' => 'article', 'title' => 'Refused', 'body' =>
        ['value' => '<img src="x" alt="x" onerror="window.executed = true">', 'format' => 'plain_text']]);
        $n->save(); echo $n->id();`)
    );
    const dora = await editor('dora');
    await dora.edit(id);
    await format(dora).selectOption('full_html');
    const confirm = dora.page.locator('.ui-dialog button', { hasText: 'Continue' });
    await confirm
      .waitFor({ timeout: 3000 })
      .then(() => confirm.click())
      .catch(() => {});
    await expect(dora.body).toBeVisible();
    await dora.title.evaluate((title) => title.removeAttribute('required'));
    await dora.title.fill('');
    await Promise.all([
      dora.page.waitForEvent('load'),
      dora.form.locator('[data-drupal-selector="edit-submit"]').first().click(),
    ]);
    await expect(format(dora)).toHaveValue('full_html');
    await expect(dora.body).toBeVisible();
    expect(await executed(dora)).toBe(false);
    await dora.title.fill('Accepted');
    await dora.save(id);
    const [stored, value] = saved(id);
    expect(stored).toBe('full_html');
    expect(value).not.toContain('onerror');
  });
});
