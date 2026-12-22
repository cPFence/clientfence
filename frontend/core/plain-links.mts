/**
 * Takes the escapes out of plain addresses (https\://a.com/x?a=1\&b=2, www\.a.com, me\@a.com) in the Markdown an editor
 * saves: the server makes a link of a bare address only. Code and other text stay as they are, and so do an escaped "|"
 * (it would end a table cell) and an escaped backtick (it would open code).
 */
export function unescapeLinks(markdown: string): string {
  // Code as in escapeTags() (markdown-tags.mts), or an escaped address: a URL where the server looks for one (after a
  // space or one of *_~( only) to the next space, "<" or code span, or an email address to its "@" (its host has no escapes).
  return markdown.replace(
    /(```[\s\S]*?```|~~~[\s\S]*?~~~|(?<!\\)(`+)[\s\S]*?(?<!`)\2(?!`))|(?<![^\s*_~(])(?:https?\\:|www\\\.)(?:\\[^\s<]|[^\s<`\\])*|(?<![\w.+\\-])(?:\\?[\w.+-])+\\@/gi,
    (match, code: string | undefined) => (code !== undefined ? match : match.replace(/\\([!-/:-@[-_{}~])/g, '$1')),
  );
}
