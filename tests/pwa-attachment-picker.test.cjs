const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

function browser() {
  const inputs = [];
  const window = new EventTarget();
  const document = {
    createElement() {
      const input = new EventTarget();
      Object.assign(input, {style: {}, files: [], click() { this.clicked = true; }, remove() { this.removed = true; }});
      inputs.push(input);
      return input;
    },
    body: {appendChild(input) { input.attached = true; }},
  };
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../public/absen/attachment-picker.js'), 'utf8'), {
    window, document, Uint8Array, setTimeout, clearTimeout, Error,
  });
  return {window, inputs, pick: (...args) => window.semarPickAttachments(...args)};
}

const pdf = (name = 'surat.pdf', size = 4) => ({
  name, size, type: 'application/pdf', arrayBuffer: async () => Uint8Array.from([37, 80, 68, 70]).buffer,
});

test('PDF selection survives returning focus more than 500 ms before change', async () => {
  const b = browser();
  const result = b.pick('pdf', false, 5 * 1048576);
  const input = b.inputs[0];
  assert.equal(input.clicked, true);
  assert.equal(input.attached, true);
  assert.match(input.accept, /application\/pdf/);
  b.window.dispatchEvent(new Event('focus'));
  await new Promise(resolve => setTimeout(resolve, 650));
  assert.equal(input.removed, undefined);
  input.files = [pdf('SURAT.PDF')];
  input.dispatchEvent(new Event('change'));
  const files = await result;
  assert.equal(files[0].name, 'SURAT.PDF');
  assert.equal(files[0].mime, 'application/pdf');
  assert.deepEqual([...files[0].bytes], [37, 80, 68, 70]);
  assert.equal(input.removed, true);
});

test('explicit cancellation and a new pick release the previous picker', async () => {
  const b = browser();
  const first = b.pick('pdf', false, 1024);
  const second = b.pick('pdf', false, 1024);
  assert.equal((await first).length, 0);
  b.inputs[1].dispatchEvent(new Event('cancel'));
  assert.equal((await second).length, 0);
  assert.ok(b.inputs.every(input => input.removed));
});

for (const [label, file, message] of [
  ['oversized', pdf('surat.pdf', 6 * 1048576), /maksimal 5 MB/],
  ['empty', pdf('surat.pdf', 0), /Berkas kosong/],
  ['wrong extension', pdf('surat.jpg'), /Format lampiran/],
  ['unreadable', {...pdf(), arrayBuffer: async () => { throw new Error('File tidak dapat dibaca'); }}, /tidak dapat dibaca/],
]) {
  test(`${label} file reports an error and allows retry`, async () => {
    const b = browser();
    const result = b.pick('pdf', false, 5 * 1048576);
    const failed = assert.rejects(result, message);
    b.inputs[0].files = [file];
    b.inputs[0].dispatchEvent(new Event('change'));
    await failed;
    assert.equal(b.inputs[0].removed, true);
    const retry = b.pick('pdf', false, 1024);
    b.inputs[1].files = [pdf()];
    b.inputs[1].dispatchEvent(new Event('change'));
    assert.equal((await retry).length, 1);
  });
}

test('multiple attachments preserve names and reject more than five files', async () => {
  const b = browser();
  const result = b.pick('pdf,jpg', true, 1024);
  b.inputs[0].files = [pdf('a.pdf'), pdf('b.jpg')];
  b.inputs[0].dispatchEvent(new Event('change'));
  assert.equal((await result).map(file => file.name).join(','), 'a.pdf,b.jpg');
  const excess = b.pick('pdf', true, 1024);
  const failed = assert.rejects(excess, /Maksimal 5/);
  b.inputs[1].files = Array.from({length: 6}, () => pdf());
  b.inputs[1].dispatchEvent(new Event('change'));
  await failed;
});
