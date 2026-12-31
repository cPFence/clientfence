// @ts-nocheck -- Runtime DOM/widget integration; converted to TS without changing behavior.
/**
 * Default ClientFence rich text editor adapter.
 *
 * CKEditor is intentionally kept behind the ClientFence.editor adapter
 * contract so themes and modules do not depend on CKEditor directly.
 */
import { Autoformat } from '@ckeditor/ckeditor5-autoformat/dist/index.js';
import { AutoImage, Image, ImageStyle, ImageInsertViaUrl, ImageToolbar } from '@ckeditor/ckeditor5-image/dist/index.js';
import { BlockQuote } from '@ckeditor/ckeditor5-block-quote/dist/index.js';
import { Bold, Code, Italic, Strikethrough, Underline } from '@ckeditor/ckeditor5-basic-styles/dist/index.js';
import { ClassicEditor } from '@ckeditor/ckeditor5-editor-classic/dist/index.js';
// ClientFence core patch (CF-450): code blocks (Markdown ``` fences) in replies and texts.
import { CodeBlock } from '@ckeditor/ckeditor5-code-block/dist/index.js';
import { Essentials } from '@ckeditor/ckeditor5-essentials/dist/index.js';
import { Heading } from '@ckeditor/ckeditor5-heading/dist/index.js';
// ClientFence (CF-437): the line between a ticket reply and the signature stays a line (Markdown ---).
import { HorizontalLine } from '@ckeditor/ckeditor5-horizontal-line/dist/index.js';
import { Link } from '@ckeditor/ckeditor5-link/dist/index.js';
import { List } from '@ckeditor/ckeditor5-list/dist/index.js';
import { Markdown } from '@ckeditor/ckeditor5-markdown-gfm/dist/index.js';
import { Paragraph } from '@ckeditor/ckeditor5-paragraph/dist/index.js';
import { PasteFromOffice } from '@ckeditor/ckeditor5-paste-from-office/dist/index.js';
import { SourceEditing } from '@ckeditor/ckeditor5-source-editing/dist/index.js';
import { Table, TableToolbar } from '@ckeditor/ckeditor5-table/dist/index.js';
import { TextTransformation } from '@ckeditor/ckeditor5-typing/dist/index.js';

import '@ckeditor/ckeditor5-ui/dist/index.css';
import '@ckeditor/ckeditor5-clipboard/dist/index.css';
import '@ckeditor/ckeditor5-core/dist/index.css';
import '@ckeditor/ckeditor5-engine/dist/index.css';
import '@ckeditor/ckeditor5-enter/dist/index.css';
import '@ckeditor/ckeditor5-paragraph/dist/index.css';
import '@ckeditor/ckeditor5-select-all/dist/index.css';
import '@ckeditor/ckeditor5-typing/dist/index.css';
import '@ckeditor/ckeditor5-undo/dist/index.css';
import '@ckeditor/ckeditor5-upload/dist/index.css';
import '@ckeditor/ckeditor5-utils/dist/index.css';
import '@ckeditor/ckeditor5-watchdog/dist/index.css';
import '@ckeditor/ckeditor5-widget/dist/index.css';

import '@ckeditor/ckeditor5-autoformat/dist/index.css';
import '@ckeditor/ckeditor5-image/dist/index.css';
import '@ckeditor/ckeditor5-block-quote/dist/index.css';
import '@ckeditor/ckeditor5-basic-styles/dist/index.css';
import '@ckeditor/ckeditor5-code-block/dist/index.css';
import '@ckeditor/ckeditor5-editor-classic/dist/index.css';
import '@ckeditor/ckeditor5-essentials/dist/index.css';
import '@ckeditor/ckeditor5-heading/dist/index.css';
import '@ckeditor/ckeditor5-horizontal-line/dist/index.css';
import '@ckeditor/ckeditor5-link/dist/index.css';
import '@ckeditor/ckeditor5-list/dist/index.css';
import '@ckeditor/ckeditor5-markdown-gfm/dist/index.css';
import '@ckeditor/ckeditor5-paste-from-office/dist/index.css';
import '@ckeditor/ckeditor5-source-editing/dist/index.css';
import '@ckeditor/ckeditor5-table/dist/index.css';
import './ckeditor.css';
import { escapeTags, saveMoreMarker, showMoreMarker } from '../core/markdown-tags.mts';
import { editorLanguage } from './languages.mts';
import { findCodeFences } from '../core/code-fence.mts';
import { looksLikeMarkdown } from '../core/markdown-paste.mts';
import { unescapeLinks } from '../core/plain-links.mts';
import { UpcastWriter } from '@ckeditor/ckeditor5-engine/dist/index.js';

// Elements that only wrap text, as in the HTML some apps put on the clipboard next to (or instead of) plain text.
const PLAIN_HTML = new Set([ 'span', 'br', 'p', 'div' ]);
// Inline styles that format text: bold, italic, underline, strike-through.
const FORMAT_STYLE = /font-weight\s*:\s*(bold|[6-9]00)|font-style\s*:\s*(italic|oblique)|text-decoration[\w-]*\s*:[^;]*(underline|line-through)/i;

// Formatting, but not the styles a code editor gives the source it copies (inside a white-space: pre block).
const isFormatting = (element) => !PLAIN_HTML.has(element.localName) || (FORMAT_STYLE.test(element.getAttribute('style') ?? '')
  && !/white-space\s*:\s*pre\s*(;|$)/i.test(element.closest('[style*="white-space"]')?.getAttribute('style') ?? ''));

// The text of clipboard HTML that only wraps plain text, one line per block; null when it holds any formatting.
function plainHtmlText(html) {
  const body = new DOMParser().parseFromString(html, 'text/html').body;
  const elements = Array.from(body.querySelectorAll(':not(meta)'));
  if (elements.some(isFormatting)) return null;
  body.querySelectorAll('br').forEach((br) => br.replaceWith('\n'));
  // Innermost first, so a block that already ends a line does not add an empty one.
  elements.reverse().forEach((element) => {
    if ([ 'p', 'div' ].includes(element.localName) && !element.textContent.endsWith('\n')) element.after('\n');
  });

  return body.textContent.replace(/\u00a0/g, ' ');
}

// Pasted text written in Markdown (a drafted reply with **bold**, `code`, links or ``` blocks) is read as Markdown, so
// the reply keeps that formatting instead of saving the characters escaped (CF-450, CF-550). Formatted HTML is pasted
// as HTML, and Ctrl+Shift+V pastes the text as it is.
function PasteMarkdown(editor) {
  let asText = false;
  editor.editing.view.document.on('keydown', (evt, data) => {
    asText = (data.ctrlKey || data.metaKey) && data.shiftKey && data.keyCode === 86;
  }, { priority: 'highest' });

  editor.plugins.get('ClipboardPipeline').on('inputTransformation', (evt, data) => {
    const literal = asText;
    asText = false;
    // Content copied from an editor is already formatted; a paste inside a code block stays code.
    if (literal || data.sourceEditorId || editor.model.document.selection.anchor.parent.is('element', 'codeBlock')) return;

    let text = data.dataTransfer.getData('text/plain');
    const html = data.dataTransfer.getData('text/html');
    // The editor pastes the HTML when there is any: only HTML that wraps plain text is read for Markdown (a ``` line in
    // the plain text gives code blocks either way).
    if (html && !/^[ \t]*```/m.test(text)) {
      const htmlText = plainHtmlText(html);
      text = htmlText === null ? '' : text || htmlText;
    }

    if (looksLikeMarkdown(text)) {
      const content = editor.data.processor.toView(escapeTags(text));
      // An empty paragraph at either end keeps a code block from merging with the text around the caret.
      const writer = new UpcastWriter(editor.editing.view.document);
      if (content.getChild(0)?.is('element', 'pre')) writer.insertChild(0, writer.createElement('p'), content);
      if (content.getChild(content.childCount - 1)?.is('element', 'pre')) writer.appendChild(writer.createElement('p'), content);
      data.content = content;
    }
  });
}

// ClientFence (CF-711): the Markdown plugin escapes an address typed or pasted as text (https\://...), so it was saved as
// text nobody can click; it is saved bare, and the server makes it a link.
function PlainLinks(editor) {
  const { processor } = editor.data;
  const toData = processor.toData.bind(processor);
  processor.toData = (fragment) => unescapeLinks(toData(fragment));
}

// ClientFence (CF-926): the <!--more--> marker stays in the text as staff typed it; only on a page that turns it on (News).
function MoreMarker(editor) {
  if (!editor.config.get('moreMarker')) return;
  // Typing the marker's "->" would make an arrow of it.
  editor.config.set('typing.transformations.remove', [ 'arrowRight' ]);
  const { processor } = editor.data;
  const toView = processor.toView.bind(processor);
  const toData = processor.toData.bind(processor);
  processor.toView = (markdown) => toView(showMoreMarker(markdown));
  processor.toData = (fragment) => saveMoreMarker(toData(fragment));
}

// ClientFence (CF-473): paragraphs between ``` lines become a code block however they arrived (a phone keyboard or a paste
// of formatted HTML never reaches PasteMarkdown).
function CodeFenceParagraphs(editor) {
  // null for a paragraph holding anything but text (an image): it ends the run, so nothing in it is dropped.
  const textOf = (block) => {
    const parts = Array.from(block.getChildren(), (node) => (node.is('$text') ? node.data : node.is('element', 'softBreak') ? '\n' : null));
    return parts.includes(null) ? null : parts.join('');
  };

  editor.model.document.registerPostFixer((writer) => {
    const parents = new Set();
    for (const change of editor.model.document.differ.getChanges()) {
      if (change.type === 'attribute') continue;
      const parent = change.position.parent;
      parents.add(parent.is('element', 'paragraph') ? parent.parent : parent);
    }

    let changed = false;
    for (const parent of parents) {
      if (!parent || parent.root.rootName === '$graveyard' || !editor.model.schema.checkChild(parent, 'codeBlock')) continue;
      const children = Array.from(parent.getChildren());
      const blocks = findCodeFences(children.map((child) => (child.is('element', 'paragraph') ? textOf(child) : null)));
      for (const { start, end, code } of blocks) {
        const codeBlock = writer.createElement('codeBlock', { language: 'plaintext' });
        code.split('\n').forEach((line, i) => {
          if (i) writer.appendElement('softBreak', codeBlock);
          if (line) writer.appendText(line, codeBlock);
        });
        const caret = editor.model.document.selection.getFirstPosition();
        const typing = caret && children.slice(start, end + 1).includes(caret.parent);
        writer.insert(codeBlock, children[start], 'before');
        writer.remove(writer.createRange(writer.createPositionBefore(children[start]), writer.createPositionAfter(children[end])));
        // The closing ``` was just typed: go on writing below the block, not inside it.
        if (typing) {
          let next = codeBlock.nextSibling;
          if (!next?.is('element', 'paragraph')) {
            next = writer.createElement('paragraph');
            writer.insert(next, codeBlock, 'after');
          }
          writer.setSelection(next, 0);
        }
        changed = true;
      }
    }

    return changed;
  });
}

const uiLanguage = editorLanguage(document.documentElement.lang);
const scriptUrl = document.currentScript?.src;
let translation;

class ClientFenceCKEditor extends ClassicEditor {
  static builtinPlugins = [
    Autoformat,
    AutoImage,
    BlockQuote,
    Bold,
    Code,
    CodeBlock,
    CodeFenceParagraphs,
    Essentials,
    Heading,
    HorizontalLine,
    Image,
    ImageStyle,
    ImageInsertViaUrl,
    ImageToolbar,
    Italic,
    Link,
    List,
    Markdown,
    PlainLinks,
    MoreMarker,
    Paragraph,
    PasteFromOffice,
    PasteMarkdown,
    SourceEditing,
    Strikethrough,
    Table,
    TableToolbar,
    TextTransformation,
    Underline,
  ];

  static defaultConfig = {
    licenseKey: 'GPL',
    // The text follows the page language, so Arabic, Persian and Hebrew are typed right to left.
    // ClientFence (CF-722): the buttons too, where CKEditor has them (languages.mts).
    language: { ui: uiLanguage, content: document.documentElement.lang.split(/[-_]/)[0] || 'en' },
    toolbar: {
      items: [ 'undo', 'redo', '|', 'sourceEditing', '|', 'heading', '|',
        'bold', 'italic', 'underline', 'strikethrough', 'code', 'codeBlock', '|',
        'bulletedList', 'numberedList', '|', 'link', 'insertTable', 'blockQuote', '|',
        'insertImage', 'imageStyle:inline', 'imageStyle:wrapText', 'imageStyle:breakText'
      ],
    },
    // One language with no class, so a code block is saved as a plain ``` fence.
    codeBlock: {
      languages: [ { language: 'plaintext', label: 'Plain text', class: '' } ],
    },
    image: {
      toolbar: [ 'imageTextAlternative' ]
    },
    table: {
      defaultHeadings: {
        rows: 1
      },
      contentToolbar: [ 'tableColumn', 'tableRow', 'mergeTableCells' ],
    },
  };
}

// Loaded once, next to this script and with its version. If it does not load, the buttons are in English.
const loadTranslation = () => (translation ??= new Promise((resolve) => {
  if (uiLanguage === 'en' || !scriptUrl) return resolve();
  const script = document.createElement('script');
  script.src = scriptUrl.replace(/ckeditor\.js/, `translations/${uiLanguage}.js`);
  script.onload = script.onerror = () => resolve();
  document.head.append(script);
}));

window.ClientFence.editor.registerAdapter('ckeditor', {
  async create(element, options = {}) {
    const before = element.value;
    await loadTranslation();
    // Staff who began to type while it loaded go on typing in the editor.
    const typing = element === document.activeElement && element.value !== before;
    const { adapter, ...editorOptions } = options;
    if (editorOptions.language) {
      editorOptions.language = { ...editorOptions.language, ui: uiLanguage };
    }
    // Tag-like text in a saved description ("Protect <domain>") survives the editor (markdown-tags.mts).
    if (element instanceof HTMLTextAreaElement) {
      element.value = escapeTags(element.value);
    }

    const editor = await ClientFenceCKEditor.create(element, editorOptions);
    if (typing) {
      editor.focus();
    }
    // ClientFence (CF-1033): text typed in the Source view reaches the box as soon as the view loses the focus, so before a
    // click on a send button; CKEditor writes it back only when the view is left or getData() is called.
    editor.ui.view.element.addEventListener('change', () => editor.plugins.get('SourceEditing').updateEditorData());
    return editor;
  },
});
