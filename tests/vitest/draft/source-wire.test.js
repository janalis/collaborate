import { SourceAdapter } from '../../../assets/draft/source-adapter.js';
import histories from '../../Fixtures/wire/source-histories.json';

// The server's DraftSource renders these same histories (tests/Unit/Draft/DraftSourceTest.php).

const adapters = [];
afterEach(() => {
  for (const adapter of adapters.splice(0)) adapter.destroy();
});

test.each(histories.map((history) => [history.name, history]))('%s', (_, { initial, events, text }) => {
  const reopened = new SourceAdapter({ initial, events });
  const live = new SourceAdapter(initial);
  adapters.push(reopened, live);
  expect(reopened.value).toBe(text);
  // Batch by batch, as a page receives the journal, through the incremental projection where it applies.
  for (const [version, event] of events.entries()) {
    live.value;
    live.receive({ version, operations: [event] });
  }
  expect(live.value).toBe(text);
});
