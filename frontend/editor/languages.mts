/**
 * ClientFence (CF-722): the languages the text editor's buttons are shown in, by CKEditor's own codes. The build
 * copies these files of CKEditor and a page loads the one of its language. Bosnian, Slovenian and Kannada stay in
 * English because CKEditor translates only a few buttons there; Filipino and Georgian it does not have.
 */
export const EDITOR_LANGUAGES = [
  'ar', 'az', 'bg', 'bn', 'cs', 'da', 'de', 'el', 'es', 'et', 'fa', 'fi', 'fr', 'he', 'hi', 'hr', 'hu', 'id', 'it',
  'ja', 'ko', 'ms', 'nl', 'no', 'pl', 'pt', 'pt-br', 'ro', 'ru', 'sk', 'sq', 'sr', 'sr-latn', 'sv', 'th', 'tr', 'uk',
  'ur', 'uz', 'vi', 'zh', 'zh-cn',
];

const NAMES: Record<string, string> = { nb: 'no', 'sr-rs': 'sr-latn', 'sr-cyrl-rs': 'sr' };

/** CKEditor's code for a page language such as "pt_BR" or "sr-Cyrl-RS", or "en". */
export function editorLanguage(pageLanguage: string): string {
  const full = pageLanguage.toLowerCase().replaceAll('_', '-');
  const short = full.split('-')[0];
  return [NAMES[full], full, NAMES[short], short].find((code) => code && EDITOR_LANGUAGES.includes(code)) ?? 'en';
}
