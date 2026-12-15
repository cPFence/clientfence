import assert from 'node:assert/strict';
import { test } from 'node:test';

import { looksLikeMarkdown } from '../markdown-paste.mts';

test('bold, inline code, a link or a code fence is read as Markdown', () => {
  assert.equal(looksLikeMarkdown('1. Open **Edit Configuration Files** in the panel'), true);
  assert.equal(looksLikeMarkdown('**a**'), true);
  assert.equal(looksLikeMarkdown('The table prefix is `wpm2id_` here'), true);
  assert.equal(looksLikeMarkdown('See the [setup guide](https://example.com/docs/setup).'), true);
  assert.equal(looksLikeMarkdown('Run this:\n```bash\nwp cache flush\n```'), true);
  assert.equal(looksLikeMarkdown('Run this:\n  ```\nls\n  ```'), true);
});

test('plain text, globs, logs and code keep their characters as typed', () => {
  assert.equal(looksLikeMarkdown('Upload *.php and *.js files'), false);
  assert.equal(looksLikeMarkdown('Search src/**/*.php and lib/**/*.js'), false);
  assert.equal(looksLikeMarkdown('a * b = c and 2 ** 8'), false);
  assert.equal(looksLikeMarkdown('** not bold **'), false);
  assert.equal(looksLikeMarkdown('Rename snake_case_name to __init__'), false);
  assert.equal(looksLikeMarkdown('A lone ` backtick'), false);
  assert.equal(looksLikeMarkdown('Call handlers[name](event) on change'), false);
  assert.equal(looksLikeMarkdown('Hello,\n\n- the site is back\n1. step one\n# 42 left\n    indented log line\n\nThanks'), false);
  assert.equal(looksLikeMarkdown(''), false);
});
