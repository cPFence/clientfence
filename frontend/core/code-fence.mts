// A paragraph whose whole text is ``` (the opening one may carry a language word, which is dropped).
const OPEN = /^[ \t]*```[ \t]*[\w+#.-]*[ \t]*$/;
const CLOSE = /^[ \t]*```[ \t]*$/;

/**
 * Finds the Markdown code fences in a run of paragraph texts (null for a block that is not a paragraph, which ends the
 * run): each opening ``` with the next closing ``` gives its indexes and the lines between them, joined with "\n".
 * A fence without its pair is left alone (it may still be being typed).
 */
export function findCodeFences(texts: (string | null)[]): { start: number; end: number; code: string }[] {
  const blocks = [];
  let start = -1;
  texts.forEach((text, i) => {
    if (text === null) {
      start = -1;
    } else if (start < 0) {
      start = OPEN.test(text) ? i : -1;
    } else if (CLOSE.test(text)) {
      blocks.push({ start, end: i, code: texts.slice(start + 1, i).join('\n') });
      start = -1;
    }
  });

  return blocks;
}
