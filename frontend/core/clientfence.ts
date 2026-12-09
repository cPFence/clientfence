// @ts-nocheck -- Runtime DOM/widget integration; converted to TS without changing behavior.
import { formatCurrencyAmount } from './currency-format.mts';

/**
 * ClientFence browser runtime.
 *
 * This file contains browser platform APIs shared by themes and modules.
 */
(function (window, document) {
  'use strict';

  const ClientFence = window.ClientFence || {};
  const readyCallbacks = [];
  const editorsByElement = new WeakMap();
  const editorsByName = new Map();
  const adapters = new Map();
  const cookieNames = Object.freeze({
    locale: 'clientfence_locale',
    timezone: 'clientfence_timezone',
  });

  function runReadyCallback(callback) {
    try {
      callback(ClientFence);
    } catch (error) {
      console.error('ClientFence ready callback failed:', error);
    }
  }

  ClientFence.ready = function (callback) {
    if (typeof callback !== 'function') {
      return;
    }

    if (document.readyState === 'loading') {
      readyCallbacks.push(callback);
      return;
    }

    runReadyCallback(callback);
  };

  document.addEventListener('DOMContentLoaded', function () {
    // ClientFence: before the ready callbacks start the editors, so an editor opens with the draft (CF-366).
    restoreDrafts();
    while (readyCallbacks.length > 0) {
      runReadyCallback(readyCallbacks.shift());
    }
    migrateCookie(cookieNames.locale, 'fb_locale', 365);
    initTimezone();
  });

  ClientFence.ui = Object.assign({
    notify(message, type = 'info') {
      if (typeof ClientFence.message === 'function') {
        ClientFence.message(message, type);
        return;
      }

      if (type === 'error') {
        console.error(message);
        return;
      }

      console.info(message);
    },
  }, ClientFence.ui || {});

  ClientFence.cookieCreate = ClientFence.cookieCreate || function (name, value, days) {
    let expires = '';

    if (days) {
      const date = new Date();
      date.setTime(date.getTime() + days * 24 * 60 * 60 * 1000);
      expires = `; expires=${date.toUTCString()}`;
    }

    document.cookie = `${name}=${value}${expires}; path=/`;
  };

  ClientFence.cookieRead = ClientFence.cookieRead || function (name) {
    const nameEQ = `${name}=`;
    const cookies = document.cookie.split(';');

    for (let i = 0; i < cookies.length; i++) {
      let cookie = cookies[i];
      while (cookie.charAt(0) === ' ') {
        cookie = cookie.substring(1);
      }
      if (cookie.indexOf(nameEQ) === 0) {
        return cookie.substring(nameEQ.length);
      }
    }

    return null;
  };

  function migrateCookie(name, legacyName, days) {
    const currentValue = ClientFence.cookieRead(name);
    const legacyValue = ClientFence.cookieRead(legacyName);

    if (!currentValue && legacyValue) {
      ClientFence.cookieCreate(name, legacyValue, days);
    }
    if (legacyValue !== null) {
      ClientFence.cookieCreate(legacyName, '', -1);
    }

    return currentValue || legacyValue;
  }

  ClientFence.cookieNames = cookieNames;

  ClientFence.currency = Object.assign({
    format: formatCurrencyAmount,
  }, ClientFence.currency || {});

  // Returns the IANA timezone identifier the browser is running in, or null.
  // Used by signup and the public layout so guests see dates in their own zone.
  ClientFence.detectTimezone = ClientFence.detectTimezone || function () {
    try {
      const tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
      if (typeof tz === 'string' && tz.length > 0) {
        return tz;
      }
    } catch (error) {
      // Intl not available - silently fall through.
    }

    return null;
  };

  // Seeds the `clientfence_timezone` cookie and pre-selects the detected timezone on any
  // `<select data-timezone-select>` that doesn't already have a value. Lets the
  // server pre-fill a stored timezone without being clobbered by the auto-detect.
  function initTimezone() {
    const detected = ClientFence.detectTimezone();
    if (!detected) {
      return;
    }

    if (!migrateCookie(cookieNames.timezone, 'fb_timezone', 365)) {
      ClientFence.cookieCreate(cookieNames.timezone, detected, 365);
    }

    const selects = document.querySelectorAll('select[data-timezone-select]');
    selects.forEach(function (select) {
      if (select.value) {
        return;
      }

      const option = Array.from(select.options).find(function (opt) {
        return opt.value === detected;
      });
      if (option) {
        select.value = detected;
      }
    });
  }

  ClientFence.initTimezone = initTimezone;

  // ClientFence core patch (CF-366): ticket reply drafts. A text box with data-draft-key keeps what was typed in this
  // browser until it is sent, under the signed-in user that the layout names (data-cf-draft-user), so a page refresh
  // loses nothing and another user of the browser never sees it. Signing out (data-cf-draft-clear) drops the user's drafts.
  const draftTimers = new Map();

  function draftUser() {
    return document.querySelector('[data-cf-draft-user]');
  }

  function draftStorageKey(element) {
    const user = draftUser()?.dataset.cfDraftUser;
    return user && element.dataset.draftKey ? `cf-draft:${user}:${element.dataset.draftKey}` : null;
  }

  function writeDraft(element, value) {
    clearTimeout(draftTimers.get(element));
    draftTimers.delete(element);
    const key = draftStorageKey(element);
    if (!key) {
      return;
    }
    try {
      if (value.trim() !== '') {
        localStorage.setItem(key, value);
      } else {
        localStorage.removeItem(key);
      }
    } catch {
      // No storage (private mode, full): the box works without drafts.
    }
  }

  function scheduleDraftSave(element) {
    if (!element?.dataset?.draftKey) {
      return;
    }
    clearTimeout(draftTimers.get(element));
    // An editor keeps its box's value in step (syncElementData), so the value is the text for both kinds of box.
    draftTimers.set(element, setTimeout(() => writeDraft(element, element.value), 500));
  }

  function restoreDrafts() {
    document.querySelectorAll('textarea[data-draft-key]').forEach((element) => {
      const key = draftStorageKey(element);
      let draft = null;
      try {
        draft = key ? localStorage.getItem(key) : null;
      } catch {
        return;
      }
      if (!draft) {
        return;
      }
      // The draft takes the place of what the page put in the box (the staff greeting and signature).
      const original = element.value;
      element.value = draft;
      const user = draftUser();
      const hint = document.createElement('div');
      hint.className = 'form-text';
      hint.textContent = `${user.dataset.cfDraftRestored || ''} `;
      const discard = document.createElement('a');
      discard.href = '#';
      discard.setAttribute('role', 'button');
      discard.textContent = user.dataset.cfDraftDiscard || '';
      discard.addEventListener('click', (event) => {
        event.preventDefault();
        const editor = editorsByElement.get(element);
        if (editor) {
          editor.setData(original);
        } else {
          element.value = original;
        }
        writeDraft(element, '');
        hint.remove();
      });
      hint.append(discard);
      // An editor shows right after its box, so the hint stays under it.
      element.after(hint);
    });
  }

  // Capture: a page's own input event (the client Quote button) does not bubble.
  document.addEventListener('input', (event) => scheduleDraftSave(event.target), true);
  // What was typed in the last half second before a refresh is kept too.
  window.addEventListener('pagehide', () => draftTimers.forEach((timer, element) => writeDraft(element, element.value)));
  document.addEventListener('click', (event) => {
    const user = draftUser()?.dataset.cfDraftUser;
    if (!user || !event.target.closest?.('[data-cf-draft-clear]')) {
      return;
    }
    draftTimers.forEach((timer) => clearTimeout(timer));
    draftTimers.clear();
    try {
      Object.keys(localStorage).filter((key) => key.startsWith(`cf-draft:${user}:`)).forEach((key) => localStorage.removeItem(key));
    } catch {
      // No storage: nothing was kept.
    }
  });

  ClientFence.drafts = {
    // After a successful send: the form's drafts are done with.
    clear(form) {
      form?.querySelectorAll('[data-draft-key]').forEach((element) => writeDraft(element, ''));
    },
  };

  function getEditorName(element) {
    return element.getAttribute('name') || element.id || null;
  }

  function syncElementData(element, editor) {
    const data = editor.getData();
    if ('value' in element) {
      element.value = data;
    } else {
      element.textContent = data;
    }
  }

  function normalizeEditor(element, editor) {
    if (!editor || typeof editor.getData !== 'function' || typeof editor.setData !== 'function') {
      throw new Error('Editor adapters must return getData() and setData() methods.');
    }

    return {
      raw: editor.raw || editor,
      getData: () => editor.getData(),
      setData: (value) => editor.setData(value),
      focus: () => {
        if (typeof editor.focus === 'function') {
          editor.focus();
          return;
        }

        if (editor.editing?.view?.focus) {
          editor.editing.view.focus();
        }
      },
      destroy: () => {
        if (typeof editor.destroy === 'function') {
          return editor.destroy();
        }

        return Promise.resolve();
      },
      onChange: (callback) => {
        if (typeof editor.onChange === 'function') {
          return editor.onChange(callback);
        }

        if (editor.model?.document?.on) {
          editor.model.document.on('change:data', callback);
        }
      },
      element,
      name: getEditorName(element),
      required: element.dataset.editorRequired === 'true',
    };
  }

  ClientFence.editor = Object.assign({
    registerAdapter(name, adapter) {
      if (!name || !adapter || typeof adapter.create !== 'function') {
        throw new Error('Editor adapter registration requires a name and create() method.');
      }

      adapters.set(name, adapter);
    },

    async create(element, options = {}) {
      if (!element) {
        throw new Error('Cannot initialize an editor without an element.');
      }

      const adapterName = options.adapter || 'ckeditor';
      const adapter = adapters.get(adapterName);
      if (!adapter) {
        throw new Error(`Editor adapter "${adapterName}" is not registered.`);
      }

      if (element.hasAttribute('required')) {
        element.dataset.editorRequired = 'true';
        element.removeAttribute('required');
      }

      const rawEditor = await adapter.create(element, options);
      const editor = normalizeEditor(element, rawEditor);

      syncElementData(element, editor);
      // ClientFence: an editor's text (typed, a canned response, an inserted AI draft) is kept as a draft too (CF-366).
      editor.onChange(() => {
        syncElementData(element, editor);
        scheduleDraftSave(element);
      });

      editorsByElement.set(element, editor);
      // ClientFence: the first editor keeps its name (a page's reply editor, not the New Client Ticket popup's).
      if (editor.name && !editorsByName.has(editor.name)) {
        editorsByName.set(editor.name, editor);
      }

      element.editor = editor;
      element.setAttribute('data-editor', 'true');

      return editor;
    },

    init(selector, options = {}) {
      document.querySelectorAll(selector).forEach((element) => {
        if (editorsByElement.has(element)) {
          return;
        }

        ClientFence.editor.create(element, options).catch((error) => {
          console.error('Editor initialization error:', error);
        });
      });
    },

    get(name) {
      return editorsByName.get(name) || null;
    },

    getForElement(element) {
      return editorsByElement.get(element) || null;
    },

    all() {
      return Array.from(editorsByName.values());
    },

    syncForm(form, formData) {
      const formElements = new Set(Array.from(form.elements || []));

      editorsByName.forEach((editor, name) => {
        if (!formElements.has(editor.element)) {
          return;
        }

        syncElementData(editor.element, editor);
        formData.set(name, editor.getData());
      });
    },

    validateForm(form) {
      const formElements = new Set(Array.from(form.elements || []));

      for (const editor of editorsByName.values()) {
        if (!formElements.has(editor.element)) {
          continue;
        }

        if (editor.required && editor.getData().trim() === '') {
          return false;
        }
      }

      return true;
    },
  }, ClientFence.editor || {});

  window.ClientFence = ClientFence;
}(window, document));
