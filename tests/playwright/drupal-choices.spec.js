import { drush, event, expect, test } from './lib/drupal.js';

// An event's topic, a select: Drupal offers an unpublished term to who administers the taxonomy alone (dora).
const GRANTED = 'collaborate_test_topics';

const topic = (id) =>
  drush(`\\Drupal::entityTypeManager()->getStorage('node')->resetCache();
    echo \\Drupal\\node\\Entity\\Node::load(${id})->get('field_topic')->entity?->label();`);

const removed = `
  \\Drupal\\field\\Entity\\FieldStorageConfig::loadByName('node', 'field_topic')?->delete();
  field_purge_batch(50);
  \\Drupal\\taxonomy\\Entity\\Vocabulary::load('topics')?->delete();
  \\Drupal\\user\\Entity\\Role::load('${GRANTED}')?->delete();`;

test.describe('a choice some editors are not offered', () => {
  test.beforeAll(() => {
    drush(`${removed}
      \\Drupal\\taxonomy\\Entity\\Vocabulary::create(['vid' => 'topics', 'name' => 'Topics'])->save();
      foreach (['Arts' => 1, 'Books' => 1, 'Embargoed' => 0] as $name => $status) {
        \\Drupal\\taxonomy\\Entity\\Term::create(['vid' => 'topics', 'name' => $name, 'status' => $status])->save();
      }
      \\Drupal\\field\\Entity\\FieldStorageConfig::create(['field_name' => 'field_topic', 'entity_type' => 'node',
        'type' => 'entity_reference', 'settings' => ['target_type' => 'taxonomy_term']])->save();
      \\Drupal\\field\\Entity\\FieldConfig::create(['field_name' => 'field_topic', 'entity_type' => 'node',
        'bundle' => 'event', 'label' => 'Topic', 'settings' => ['handler' => 'default:taxonomy_term',
          'handler_settings' => ['target_bundles' => ['topics' => 'topics']]]])->save();
      \\Drupal::service('entity_display.repository')->getFormDisplay('node', 'event')
        ->setComponent('field_topic', ['type' => 'options_select'])->save();
      \\Drupal\\user\\Entity\\Role::create(['id' => '${GRANTED}', 'label' => 'Topics',
        'permissions' => ['administer taxonomy']])->save();
      user_load_by_name('dora')->addRole('${GRANTED}')->save();`);
  });

  test.afterAll(() => {
    drush(`user_load_by_name('dora')->removeRole('${GRANTED}')->save(); ${removed}`);
  });

  test('holds the Save that would undo it, until its editor picks another', async ({ editor }) => {
    const id = event('Embargoed', '2027-05-14T12:30:00');
    const alice = await editor('alice');
    const dora = await editor('dora');
    await alice.edit(id);
    await dora.edit(id);
    const select = (page) => page.form.locator('select[name="field_topic"]');
    await expect(select(alice).locator('option', { hasText: 'Embargoed' })).toHaveCount(0);
    await select(dora).selectOption({ label: 'Embargoed' });
    await expect(alice.bar).toContainText('Unsaved changes');
    await dora.save(id);
    expect(topic(id)).toBe('Embargoed');

    await alice.title.fill('Renamed by Alice');
    await alice.page.locator('[data-collaborate-bar] [data-collaborate-save]').click();
    await expect(alice.form).toHaveAttribute('data-collaborate-state', 'conflict');
    const conflict = alice.page.locator('.collaborate-conflicts__field');
    await expect(conflict).toHaveCount(1);
    await expect(conflict.locator('[data-draft-field="field_topic"]')).toHaveText('Embargoed');
    expect(topic(id)).toBe('Embargoed');

    await select(alice).selectOption({ label: 'Books' });
    await alice.save(id);
    expect(topic(id)).toBe('Books');

    // A page opened on such a choice says none, and holds nothing for it.
    await dora.edit(id);
    await select(dora).selectOption({ label: 'Embargoed' });
    await dora.save(id);
    await alice.edit(id);
    await expect(select(alice)).toHaveValue('_none');
    await alice.title.fill('Renamed again');
    await alice.save(id);
  });
});
