import { textChange } from '@janalis/collaborate/ckeditor5/text-change.js';
import { HeadlessSession } from '@janalis/collaborate/draft/headless-session.js';

// The host's part: its endpoints, its controls and the selection. HeadlessSession serializes the journal calls;
// a production host can wake it with a private hub notice instead of a short interval.
const root = document.querySelector('#shared-text');
const session = JSON.parse(root.dataset.session);
const source = document.querySelector('#source');
const preview = document.querySelector('#preview');
const status = document.querySelector('#status');
const request = async (action, payload) => {
  const response = await fetch(root.dataset.endpoint, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': root.dataset.token },
    body: JSON.stringify({ action, grant: session.grant, ...payload }),
  });
  if (response.status === 409) return null;
  if (!response.ok) throw Object.assign(new Error(`HTTP ${response.status}`), { status: response.status });
  return response.json();
};
const shared = new HeadlessSession({
  state: session.state,
  request,
  interval: 150,
  // A remote edit maps the active selection through the shared model.
  remote: (apply) => {
    const selection =
      document.activeElement === source ? shared.adapter.track(source.selectionStart, source.selectionEnd) : null;
    try {
      apply();
      render();
      if (selection) source.setSelectionRange(selection.start, selection.end);
    } finally {
      selection?.detach();
    }
  },
  onStatus: (state, error) => {
    status.textContent = error
      ? state === 'stopped'
        ? 'Reload to recover this session.'
        : `Disconnected: ${error.message}`
      : state === 'saving'
        ? 'Saving'
        : 'Saved';
  },
});
const adapter = shared.adapter;
const render = () => {
  if (source.value !== adapter.value) source.value = adapter.value;
  preview.textContent = adapter.value;
  document.querySelector('#undo').disabled = !adapter.canUndo;
  document.querySelector('#redo').disabled = !adapter.canRedo;
};
adapter.subscribe(render);
render();
let composing = false;
const input = () => {
  if (composing) return;
  const { prefix, end, inserted } = textChange(adapter.value, source.value);
  adapter.transact([{ start: prefix, end, text: inserted }]);
};
source.addEventListener('input', input);
source.addEventListener('compositionstart', () => {
  composing = true;
  shared.pause();
});
source.addEventListener('compositionend', () => {
  composing = false;
  input();
  shared.resume();
});
document.querySelector('#wrap').addEventListener('click', () => {
  const start = source.selectionStart;
  const end = source.selectionEnd;
  if (start === end) return;
  adapter.transact([
    { start, end: start, text: '[' },
    { start: end, end, text: ']' },
  ]);
});
document.querySelector('#undo').addEventListener('click', () => adapter.undo());
document.querySelector('#redo').addEventListener('click', () => adapter.redo());
window.addEventListener('pagehide', () => shared.destroy());
