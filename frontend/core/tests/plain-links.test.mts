import assert from 'node:assert/strict';
import { test } from 'node:test';

import { unescapeLinks } from '../plain-links.mts';

test('an escaped address is saved bare', () => {
  // What the editor's Markdown converter writes for https://a.com/my_file?a=1&b=2*3&c[]=~4
  assert.equal(unescapeLinks('See https\\://a.com/my_file?a=1\\&b=2\\*3\\&c\\[]=\\~4 now'), 'See https://a.com/my_file?a=1&b=2*3&c[]=~4 now');
  assert.equal(unescapeLinks('http\\://a.com\nwww\\.a.com/\\_x'), 'http://a.com\nwww.a.com/_x');
  assert.equal(unescapeLinks('Mail me\\@a.com or \\_my.name+x\\@a.com'), 'Mail me@a.com or _my.name+x@a.com');
});

test('Markdown around an address still works', () => {
  assert.equal(unescapeLinks('**https\\://a.com/x** _https\\://a.com/x_ (https\\://a.com/x)'), '**https://a.com/x** _https://a.com/x_ (https://a.com/x)');
  assert.equal(unescapeLinks('**me\\@a.com**, ~~www\\.a.com~~ \\*'), '**me@a.com**, ~~www.a.com~~ \\*');
  assert.equal(unescapeLinks('| https\\://a.com/a\\|b\\&c | \\*d\\* |'), '| https://a.com/a\\|b&c | \\*d\\* |');
});

test('other text and code keep their backslashes', () => {
  const kept = [
    '\\*note\\* and\n\\- item, 1\\. item, \\<domain>',
    '`https\\://a.com` and ``me\\@a.com ` www\\.a.com``',
    '```\nhttps\\://a.com\n```\n~~~\nme\\@a.com\n~~~',
    'Link:https\\://a.com/\\*x\\*',
    '[my\\_file](https://a.com/my\\_file)',
  ];
  for (const text of kept) assert.equal(unescapeLinks(text), text);
  assert.equal(unescapeLinks('\\*a\\* https\\://a.com/x \\*b\\*'), '\\*a\\* https://a.com/x \\*b\\*');
  assert.equal(unescapeLinks('git\\@a.com:\\_b\\_/c'), 'git@a.com:\\_b\\_/c');
  assert.equal(unescapeLinks('https\\://a.com\\<b>\\` `\\&`'), 'https://a.com\\<b>\\` `\\&`');
});
