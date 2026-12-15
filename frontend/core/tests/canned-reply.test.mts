import assert from 'node:assert/strict';
import { test } from 'node:test';

import { insertCannedReply } from '../canned-reply.mts';

const canned = 'Please **restart** the service:\n\n```\nsystemctl restart app\n```';
const signature = '---\n\nKind regards,\nJane\nSupport Team';

test('a canned response takes the empty line above the line and the signatures, as Markdown', () => {
  assert.equal(
    insertCannedReply(`Hello Test,\n\n\u00a0\n\n${signature}`, canned, signature),
    `Hello Test,\n\n${canned}\n\n${signature}`,
  );
  // The reply box as the page gives it, before an editor reads it.
  assert.equal(
    insertCannedReply('Hello Test,\n\n\n&nbsp;\n\n---\n\nSupport Team', 'Fixed.', '---\n\nSupport Team'),
    'Hello Test,\n\nFixed.\n\n---\n\nSupport Team',
  );
});

test('a response that starts with an indented code block keeps its indent', () => {
  assert.equal(
    insertCannedReply('Hello Test,\n\n\u00a0\n\n---\n\nJane', '\n    systemctl restart app\n\nDone.\n', '---\n\nJane'),
    'Hello Test,\n\n    systemctl restart app\n\nDone.\n\n---\n\nJane',
  );
});

test('a signature that starts with its own line keeps it, with no second one', () => {
  const own = '______________\nKind regards,\nJane';
  assert.equal(insertCannedReply(`Hello Test,\n\n\u00a0\n\n${own}`, 'Fixed.', own), `Hello Test,\n\nFixed.\n\n${own}`);
});

test('a help desk signature with its own line goes below the staff one, and the response above both', () => {
  const both = '---\n\nThanks,\nDev Support Agent\n\n---\n\nTest Desk';
  assert.equal(
    insertCannedReply(`Hello Test,\n\nI checked it.\n\n\u00a0\n\n${both}`, canned, both),
    `Hello Test,\n\nI checked it.\n\n${canned}\n\n${both}`,
  );
  // The staff signature edited in the reply: the lines still mark the block.
  assert.equal(
    insertCannedReply('Hello Test,\n\n---\n\nThanks, Jane\n\n---\n\nTest Desk', 'Fixed.', both),
    'Hello Test,\n\nFixed.\n\n---\n\nThanks, Jane\n\n---\n\nTest Desk',
  );
});

test('what is written stays, and a second response follows the first, lines in it included', () => {
  const first = insertCannedReply('Hello Test,\n\nI checked it.\n\n---\n\nJane', 'Part one.\n\n---\n\nSee below.', '---\n\nJane');
  assert.equal(first, 'Hello Test,\n\nI checked it.\n\nPart one.\n\n---\n\nSee below.\n\n---\n\nJane');
  assert.equal(
    insertCannedReply(first, 'Part two.', '---\n\nJane'),
    'Hello Test,\n\nI checked it.\n\nPart one.\n\n---\n\nSee below.\n\nPart two.\n\n---\n\nJane',
  );
});

test('a --- line in code is not taken for a line of the signatures', () => {
  assert.equal(
    insertCannedReply('Hello,\n\n```\n---\n```\n\n---\n\nJane', 'Fixed.', '---\n\nJane'),
    'Hello,\n\n```\n---\n```\n\nFixed.\n\n---\n\nJane',
  );
});

test('without signatures, or with the signatures removed, the response goes at the end and none is added', () => {
  assert.equal(insertCannedReply('Hello Test,\n\n\n', 'Fixed.', ''), 'Hello Test,\n\nFixed.');
  assert.equal(insertCannedReply('', 'Fixed.', ''), 'Fixed.');
  assert.equal(insertCannedReply('Hello Test,\n\nAll done.', 'Fixed.', signature), 'Hello Test,\n\nAll done.\n\nFixed.');
  // Without signatures a line in the text is the text's own.
  assert.equal(insertCannedReply('Hello,\n\n---\n\nNotes', 'Fixed.', ''), 'Hello,\n\n---\n\nNotes\n\nFixed.');
});

test('with part of the signature block removed, the response goes above what is left of it', () => {
  assert.equal(
    insertCannedReply('Hello Test,\n\n---\n\nTest Desk', 'Fixed.', '---\n\nThanks,\nJane\n\n---\n\nTest Desk'),
    'Hello Test,\n\nFixed.\n\n---\n\nTest Desk',
  );
});
