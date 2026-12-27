import Litepicker from 'litepicker';

type LitepickerOptions = ConstructorParameters<typeof Litepicker>[0];

interface LitepickerDate {
  format: (format: string) => string;
}

type DateRangeInput = HTMLInputElement & {
  dataset: DOMStringMap & {
    nameFrom: string;
    nameTo: string;
  };
};

export default function initDatepickers() {
  document.querySelectorAll<HTMLInputElement>('.datepicker').forEach(element => {
    element.autocomplete = 'off';
    const datepicker = new Litepicker({
      element: element,
      resetButton: true,
      autoRefresh: true,
      format: 'YYYY-MM-DD',
      dropdowns: {
        minYear: 1930,
        months: !!element.dataset.pickMonth,
        years: !!element.dataset.pickYear
      } as LitepickerOptions['dropdowns'],
      singleMode: !isRanger(element),
      delimiter: ' to ',
      // ClientFence core patch: Bootstrap Icons from the sprite instead of an inline Tabler drawing.
      buttonText: {
        previousMonth: '<svg class="icon"><use href="#chevron-left" /></svg>',
        nextMonth: '<svg class="icon"><use href="#chevron-right" /></svg>',
        reset: '<svg class="icon"><use href="#clock-x" /></svg>',
      } as LitepickerOptions['buttonText'],
      setup: (picker) => {
        picker.on('selected', (date: LitepickerDate, dateTo?: LitepickerDate) => {
          if (isRanger(element) && dateTo) {
            setDateToEl(element.dataset.nameFrom, date.format('YYYY-MM-DD'), element);
            setDateToEl(element.dataset.nameTo, dateTo.format('YYYY-MM-DD'), element);
          }
        });
        // ClientFence core patch (CF-765): an emptied range sends empty dates, so the old ones are cleared.
        picker.on('clear:selection', () => {
          setUnreadable('');
          if (isRanger(element)) {
            setDateToEl(element.dataset.nameFrom, '', element);
            setDateToEl(element.dataset.nameTo, '', element);
          }
        });
        // Emptied by hand: the picker puts the old date back when it closes, so the clearing waits for that. A click on a day
        // still counts.
        let emptied = false;
        let open = false;
        let typed = false;
        // ClientFence core patch (CF-895): a typed range that cannot be read stays in the field, marked, and stops the form.
        let unreadable = '';
        const setUnreadable = (text: string) => {
          unreadable = text;
          element.setCustomValidity(text && (document.body.dataset.cfBadDate || 'Enter a valid date.'));
          if (!text) element.classList.remove('is-invalid');
        };
        // On leaving the field, not while typing. The picker puts the old range back when it closes, so the text is set again.
        const markUnreadable = () => {
          if (unreadable) {
            element.value = unreadable;
            element.classList.add('is-invalid');
          }
        };
        picker.on('show', () => { open = true; });
        element.addEventListener('input', () => {
          emptied = element.value.trim() === '';
          typed = !emptied;
          setUnreadable(typed && isRanger(element) && !typedDays(element.value).length ? element.value : '');
        });
        picker.on('selected', () => {
          emptied = typed = false;
          setUnreadable('');
        });
        // ClientFence core patch (CF-895): a typed range counts as a chosen one, whatever stands between its days; one day alone is that day.
        const readTyped = () => {
          const days = isRanger(element) && typed ? typedDays(element.value) : [];
          typed = false;
          if (days.length) {
            picker.setDateRange(days[0], days[days.length - 1]);
          }
          markUnreadable();
        };
        picker.on('hide', () => {
          open = false;
          if (emptied) {
            emptied = false;
            picker.clearSelection();
          }
          markUnreadable();
        });
        // ClientFence core patch (CF-776): Tab leaves the field, so the calendar closes too and does not cover the button below it.
        element.addEventListener('keydown', event => {
          if (event.key === 'Tab') {
            readTyped();
            picker.hide();
          }
        });
        // Reached with the keyboard: the calendar never opened, so it never closes.
        element.addEventListener('change', () => {
          readTyped();
          if (emptied && !open) {
            emptied = false;
            picker.clearSelection();
          }
        });
      }
    });

    // ClientFence core patch (CF-774): a list filtered by dates keeps them when another filter is applied.
    const [start, end] = [datepicker.getStartDate(), datepicker.getEndDate()];
    if (isRanger(element) && element.form?.method === 'get' && start && end) {
      setDateToEl(element.dataset.nameFrom, start.format('YYYY-MM-DD'), element);
      setDateToEl(element.dataset.nameTo, end.format('YYYY-MM-DD'), element);
    }
  });
}

// The one or two days of a typed range, in order. The whole text must be dates: with one of two misspelt, the other alone
// would be taken as a single day.
function typedDays(text: string): string[] {
  const match = /^(\d{4}-\d{2}-\d{2})(?:\D+(\d{4}-\d{2}-\d{2}))?$/.exec(text.trim());
  const days = match ? match.slice(1).filter(Boolean) : [];

  return days.every(isDay) ? days.sort() : [];
}

// Chrome reads 2027-06-31 as 1 July: a real day reads back the same.
function isDay(day: string): boolean {
  const time = Date.parse(day);

  return !Number.isNaN(time) && new Date(time).toISOString().startsWith(day);
}

function isRanger(element: HTMLInputElement): element is DateRangeInput {
  return Boolean(element.dataset.nameFrom && element.dataset.nameTo);
}

function setDateToEl(name: string, value: string, siblingEl: HTMLElement) {
  let element = document.getElementById(name) as HTMLInputElement | null;
  if (element === null) {
    element = document.createElement('input');
    element.type = 'hidden';
    element.id = name;
    element.name = name;
    element.value = value;
    siblingEl.parentNode!.insertBefore(element, siblingEl.nextSibling);
    return;
  }
  element.value = value;
}
