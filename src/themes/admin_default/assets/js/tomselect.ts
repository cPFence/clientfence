// @ts-nocheck -- Runtime DOM/widget integration; converted to TS without changing behavior.
import TomSelect from 'tom-select';
import { getCSRFToken, getBaseURL } from './utils.ts';
import { insertCannedReply } from '../../../../../frontend/core/canned-reply.mts';
import { escapeTags } from '../../../../../frontend/core/markdown-tags.mts';
globalThis.TomSelect = TomSelect;

const createTomSelectTemplate = (data, escape, options = {}) => {
  const { showIndicator = false, indicatorField = 'customProperties', labelField = 'text' } = options;

  let content = escape(data[labelField] || data.text || '');

  if (showIndicator && data[indicatorField]) {
    content = `<span class="dropdown-item-indicator">${data[indicatorField]}</span>${content}`;
  }

  return `<div>${content}</div>`;
};

export default function initTomSelectControls() {
  const localeSelectorEl = document.querySelector('.js-locale-selector');
  if (localeSelectorEl !== null) {
    const localeCookie = ClientFence.cookieNames?.locale || "clientfence_locale";
    const selectedLang = ClientFence.cookieRead(localeCookie) || localeSelectorEl.value;
    const localeSelector = new TomSelect(".js-locale-selector", {
      copyClassesToDropdown: false,
      controlClass: "ts-control locale",
      dropdownClass: "dropdown-menu ts-dropdown locale-selector-dropdown",
      optionClass: "dropdown-item",
      controlInput: false,
      items: selectedLang ? [selectedLang] : [],
      render: {
        item: (data, escape) => createTomSelectTemplate(data, escape, { showIndicator: true }),
        option: (data, escape) => createTomSelectTemplate(data, escape, { showIndicator: true }),
      },
    });

    localeSelector.on("change", (value) => {
      ClientFence.cookieCreate(localeCookie, value, 365);
      window.location.reload();
    });
  }


  const autocompleteTemplate = (item, escape) => {
    return `<div class="py-2 d-flex align-items-center text-body">
                <span>${escape(item.label)}</span>
                <small class="text-body-secondary ms-1 lh-1">#${escape(item.value)}</small>
             </div>`;
  };

  const autocompleteSelectorEls = document.querySelectorAll('.autocomplete-selector');
  if (autocompleteSelectorEls.length > 0) {
    autocompleteSelectorEls.forEach((autocompleteSelectorEl) => {
      // Skip if required data attributes are missing
      if (!autocompleteSelectorEl.dataset.resturl) {
        console.warn('Autocomplete selector missing required data-resturl attribute');
        return;
      }

      // ClientFence core patch: what the server found for this search is what is shown, such as a client found by email, which the label does not have.
      // Tom Select keeps the options of earlier searches and asks once for each text, so the values of each answer say which options count.
      const found = new Map();

      const autocompleteSelector = new TomSelect(autocompleteSelectorEl, {
        copyClassesToDropdown: false,
        dropdownClass: "dropdown-menu ts-dropdown",
        optionClass: "dropdown-item",
        valueField: "value",
        labelField: "label",
        score: (query) => (item) => (found.get(query)?.includes(item.value) ? 1 : 0),
        // At once, so Enter never takes an option of the text before; load waits by its own loadThrottle.
        refreshThrottle: 0,
        load: (query, callback) => {
          try {
            const restUrl = new URL(getBaseURL(autocompleteSelectorEl.dataset.resturl));
            restUrl.searchParams.append("search", query);
            restUrl.searchParams.append("per_page", 5);

            fetch(restUrl, {
              headers: {
                'X-CSRF-Token': getCSRFToken() || '',
              }
            })
              .then((response) => {
                if (!response.ok) throw new Error('Network response was not ok');
                return response.json();
              })
              .then((json) => {
                const items = Object.entries(json.result || {}).map(([key, value]) => ({
                  label: value,
                  value: key
                }));
                found.set(query, items.map((item) => item.value));
                callback(items);
              })
              .catch(error => {
                console.error('Autocomplete fetch error:', error);
                // It may be asked again.
                delete autocompleteSelector.loadedSearches[query];
                callback([]);
              });
          } catch (error) {
            console.error('Autocomplete URL error:', error);
            callback([]);
          }
        },
        render: {
          option: (item, escape) => autocompleteTemplate(item, escape),
          item: (item, escape) => `<span>${escape(item.label)}</span>`,
        },
      });

      autocompleteSelector.wrapper.classList.add('autocomplete-selector-wrapper');
    });
  }


  // ClientFence: multiple selects with search and a remove button per choice (Sign-in security countries).
  document.querySelectorAll('select.js-multi-select').forEach((selectEl) => {
    new TomSelect(selectEl, {
      plugins: ['remove_button'],
      maxOptions: null,
      hidePlaceholder: true,
    });
  });

  document.querySelectorAll('.canned_response_select').forEach((selectEl) => {
    const picker = new TomSelect(selectEl, {
      controlInput: false,
      maxItems: 1,
      render: {
        item: (data, escape) => `<span>${escape(data.text || '')}</span>`,
        option: (data, escape) => createTomSelectTemplate(data, escape),
      },
    });
    // ClientFence core patch: Tom Select shows the placeholder in its search field, which this one has not; the CSS shows it.
    picker.control.dataset.placeholder = picker.settings.placeholder || '';
  });

  const cannedResponseSelectorEl = document.querySelector('.canned_ticket_response');
  if (cannedResponseSelectorEl !== null && cannedResponseSelectorEl.dataset.resturl) {
    const cannedResponseSelector = cannedResponseSelectorEl.tomselect;

    cannedResponseSelector?.on('change', (value) => {
      if (!value) return;

      // ClientFence core patch (CF-553): the response goes into the reply of the picker's own form, never another editor.
      const replyBox = cannedResponseSelectorEl.closest('form')?.querySelector('textarea[name="content"]');
      if (!replyBox) return;

      try {
        // Validate we have the required data attribute
        const restUrlPath = cannedResponseSelectorEl.dataset.resturl;
        if (!restUrlPath) {
          console.error('Canned response selector missing required data-resturl attribute');
          return;
        }

        // Build URL safely
        let finalUrl;
        try {
          // Try direct URL construction first
          finalUrl = new URL(restUrlPath);
        } catch (e) {
          // Fallback: treat as relative URL
          if (!restUrlPath.startsWith('/')) {
            finalUrl = new URL('/' + restUrlPath, window.location.origin);
          } else {
            finalUrl = new URL(restUrlPath, window.location.origin);
          }
        }

        finalUrl.searchParams.append('id', value);

        fetch(finalUrl, {
          headers: {
            'X-CSRF-Token': getCSRFToken() || '',
          }
        })
          .then((response) => {
            if (!response.ok) throw new Error('Network response was not ok');
            return response.json();
          })
          .then((json) => {
            const content = json.result?.content || '';
            if (content.trim() === '') return;

            // Added to what is written, above the line and the signatures (canned-reply.mts). The editor writes the
            // signature block the page gave in the same Markdown form as the reply, as it did when it loaded the box.
            const editor = replyBox.editor;
            const signature = replyBox.dataset.signature || '';
            const data = editor?.raw?.data;
            const text = insertCannedReply(
              editor ? editor.getData() : replyBox.value,
              content,
              data && signature ? data.stringify(data.parse(escapeTags(signature))) : signature,
            );
            if (editor) {
              editor.setData(text);
            } else {
              replyBox.value = text;
              replyBox.dispatchEvent(new Event('input', { bubbles: true }));
            }
          })
          .catch(error => {
            console.error('Canned response fetch error:', error);
          });
      } catch (error) {
        console.error('Canned response error:', error);
      }
    });
  }

}
