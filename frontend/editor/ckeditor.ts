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
import { escapeTags } from '../core/markdown-tags.mts';
import { UpcastWriter } from '@ckeditor/ckeditor5-engine/dist/index.js';

// Plain text with a ``` line (a drafted reply with commands) is pasted as Markdown, so its code blocks stay code blocks.
function PasteCodeFence(editor) {
  editor.plugins.get('ClipboardPipeline').on('inputTransformation', (evt, data) => {
    const text = data.dataTransfer.getData('text/plain');
    if (/^[ \t]*```/m.test(text) && !editor.model.document.selection.anchor.parent.is('element', 'codeBlock')) {
      const content = editor.data.processor.toView(escapeTags(text));
      // An empty paragraph at either end keeps a code block from merging with the text around the caret.
      const writer = new UpcastWriter(editor.editing.view.document);
      if (content.getChild(0)?.is('element', 'pre')) writer.insertChild(0, writer.createElement('p'), content);
      if (content.getChild(content.childCount - 1)?.is('element', 'pre')) writer.appendChild(writer.createElement('p'), content);
      data.content = content;
    }
  });
}

class ClientFenceCKEditor extends ClassicEditor {
  static builtinPlugins = [
    Autoformat,
    AutoImage,
    BlockQuote,
    Bold,
    Code,
    CodeBlock,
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
    Paragraph,
    PasteFromOffice,
    PasteCodeFence,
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
    language: { ui: 'en', content: document.documentElement.lang.slice(0, 2) || 'en' },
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

window.ClientFence.editor.registerAdapter('ckeditor', {
  create(element, options = {}) {
    const { adapter, ...editorOptions } = options;
    // Tag-like text in a saved description ("Protect <domain>") survives the editor (markdown-tags.mts).
    if (element instanceof HTMLTextAreaElement) {
      element.value = escapeTags(element.value);
    }

    return ClientFenceCKEditor.create(element, editorOptions);
  },
});
