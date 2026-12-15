// A line: the reply box's own --- above the signatures (CF-437), one a signature starts with (CF-463) or one in a signature.
const SEPARATOR = /^([-_*])\1{2,}\s*$/;
const FENCE = /^\s*(```|~~~)/;
// The empty line to write in (a non-breaking space, as the editor or the page gives it).
const isBlank = (line: string): boolean => line.replace(/&nbsp;|&#x0*a0;|&#0*160;/gi, '').trim() === '';

// Where the --- lines are, outside code.
function separatorLines(lines: string[]): number[] {
  const found = [];
  let inCode = false;
  lines.forEach((line, i) => {
    if (FENCE.test(line)) {
      inCode = !inCode;
    } else if (!inCode && SEPARATOR.test(line)) {
      found.push(i);
    }
  });

  return found;
}

/**
 * Adds a canned response (Markdown) to a staff reply: after what is already written and above the signature block (the
 * line and the signatures the reply box came with, in the same Markdown form as the text; empty for none). The block
 * starts at the line that leaves below it as many lines as the block holds, so lines in the signatures or in the text
 * stay where they are; with fewer lines left (part of the block removed) it starts at the first one, and with none at
 * all the response goes at the end. The empty line to write in gives way to the response; nothing else is changed or
 * added.
 */
export function insertCannedReply(text: string, content: string, signature: string): string {
  const lines = text.split('\n');
  const inSignature = separatorLines(signature.split('\n')).length;
  const found = separatorLines(lines);
  const end = inSignature > 0 && found.length > 0 ? found[Math.max(0, found.length - inSignature)] : lines.length;

  const body = lines.slice(0, end);
  while (body.length > 0 && isBlank(body[body.length - 1])) {
    body.pop();
  }

  // Only blank lines and trailing spaces go: a response that starts with an indented code block keeps its indent.
  return [ body.join('\n'), content.replace(/^(?:[ \t]*\n)+/, '').trimEnd(), lines.slice(end).join('\n') ].filter((part) => part !== '').join('\n\n');
}
