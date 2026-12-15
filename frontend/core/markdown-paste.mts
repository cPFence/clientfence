// A ``` line, **bold** (no space just inside), a `code` span or a [link](url) (not code such as handlers[name](event)).
const MARKDOWN = /^[ \t]*```|\*\*[^\s*](?:[^*\n]*[^\s*])?\*\*|`[^`\n]+`|(?<!\w)\[[^\]\n]+\]\([^)\s]+\)/m;

/**
 * Whether pasted plain text was written in Markdown, so the editor reads it as Markdown instead of keeping its
 * asterisks and backticks as text. Lists, headings and indented lines alone do not count, so plain text, mail and
 * logs keep their lines as they are.
 */
export function looksLikeMarkdown(text: string): boolean {
  return MARKDOWN.test(text);
}
