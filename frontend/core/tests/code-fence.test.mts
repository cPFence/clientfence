import assert from 'node:assert/strict';
import { test } from 'node:test';

import { findCodeFences } from '../code-fence.mts';

test('lines between a ``` pair become one code block', () => {
  assert.deepEqual(findCodeFences(['Run this:', '```', 'cd /tmp', 'ls -la', ' ``` ', 'Done']), [
    { start: 1, end: 4, code: 'cd /tmp\nls -la' },
  ]);
});

test('a language word after the opening fence is dropped', () => {
  assert.deepEqual(findCodeFences(['```bash', 'whoami', '```']), [{ start: 0, end: 2, code: 'whoami' }]);
  assert.deepEqual(findCodeFences(['``` c++', 'x', '```']), [{ start: 0, end: 2, code: 'x' }]);
});

test('a fence without its pair, or a block between, is left alone', () => {
  assert.deepEqual(findCodeFences(['```', 'still typing']), []);
  assert.deepEqual(findCodeFences(['```', 'a', null, 'b', '```']), []);
  assert.deepEqual(findCodeFences(['```bash', 'a ```', '```js']), []);
});

test('two blocks in one reply', () => {
  assert.deepEqual(findCodeFences(['```', 'a', '```', 'text', '```', 'b', '```']), [
    { start: 0, end: 2, code: 'a' },
    { start: 4, end: 6, code: 'b' },
  ]);
});

test('empty lines inside a block are kept', () => {
  assert.deepEqual(findCodeFences(['```', 'a', '', '', 'b', '```']), [{ start: 0, end: 5, code: 'a\n\n\nb' }]);
  assert.deepEqual(findCodeFences(['```', '```']), [{ start: 0, end: 1, code: '' }]);
});
