import assert from 'node:assert/strict';
import { readdirSync } from 'node:fs';
import { test } from 'node:test';
import { EDITOR_LANGUAGES, editorLanguage } from '../../editor/languages.mts';

test('a page language gets the editor language of its script and country', () => {
  const cases = { ar_SA: 'ar', 'pt-BR': 'pt-br', pt_PT: 'pt', nb_NO: 'no', sr_RS: 'sr-latn', 'sr-Cyrl-RS': 'sr', zh_CN: 'zh-cn', zh_HK: 'zh', zh_TW: 'zh', en_US: 'en', fil_PH: 'en', bs_BA: 'en', '': 'en' };
  for (const [page, editor] of Object.entries(cases)) assert.equal(editorLanguage(page), editor, page);
});

test('every editor language is used by a shipped one', () => {
  const shipped = readdirSync(new URL('../../../src/themes/palisade/locale', import.meta.url)).filter((name) => name.includes('_')).map(editorLanguage);
  assert.deepEqual(EDITOR_LANGUAGES.filter((code) => !shipped.includes(code)), []);
});
