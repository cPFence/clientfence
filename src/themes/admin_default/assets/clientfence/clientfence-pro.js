// ClientFence Pro page (mod_clientfence_pro.html.twig; Clientfence Pro.php): Save and install saves the key
// (clientfence/pro_key_save), then it and Update modules run clientfence/pro_install and show its steps from
// clientfence/pro_install_progress. While the backup and the modules are written the site answers "updating",
// so those polls fail (a line under the steps says the site pauses) and the steps finish when the install answers.
// Server text goes in with textContent only.

const api = window.ClientFence?.api;
const page = document.querySelector('[data-cf-pro]');
const card = page?.querySelector('[data-cf-pro-steps]');

function call(endpoint, data = {}, timeoutMs = 130000) {
  return new Promise((resolve, reject) => {
    if (!api?.admin) { reject(new Error('API not loaded')); return; }
    api.makeRequest('POST', new URL(endpoint, `${api.admin.baseURL}/`).toString(), data, resolve, reject, false, timeoutMs);
  });
}

// Steps before `step` are done, `step` runs (or failed); 6 is all done.
function show(step, failed = false) {
  card.querySelectorAll('[data-cf-pro-step]').forEach((li) => {
    const n = Number(li.dataset.cfProStep);
    li.classList.toggle('is-done', n < step);
    li.classList.toggle('is-run', n === step && !failed);
    li.classList.toggle('is-bad', n === step && failed);
  });
}

async function install(key, buttons) {
  const error = card.querySelector('[data-cf-pro-error]');
  const pause = card.querySelector('[data-cf-pro-pause]');
  buttons.forEach((b) => { b.disabled = true; });
  error.hidden = true;
  card.hidden = false;
  card.scrollIntoView({ behavior: 'smooth', block: 'start' });
  let step = 1;
  // Once the key is saved (or was already), the progress file is this run's.
  let saved = key === null;
  // A poll still on its way when the install answers must not show the line again.
  let ended = false;
  show(step);
  const timer = setInterval(async () => {
    try {
      const progress = await call('clientfence/pro_install_progress');
      pause.hidden = true;
      // 6 (done) and errors come from the install's own answer: the file may still hold an earlier run's.
      if (progress?.step > step && progress.step < 6 && !progress.error) { step = progress.step; show(step); }
    } catch (e) {
      // The site answers "updating" while the modules are written.
      if (saved && !ended) pause.hidden = false;
    }
  }, 1500);
  try {
    if (key !== null) { await call('clientfence/pro_key_save', { key }); saved = true; }
    // The backup of a large database can take minutes.
    await call('clientfence/pro_install', {}, 900000);
    clearInterval(timer);
    ended = true;
    pause.hidden = true;
    show(6);
    card.querySelector('[data-cf-pro-done]').hidden = false;
    // Time to read the done line (a first install says which modules stay off).
    setTimeout(() => window.location.reload(), 6000);
  } catch (e) {
    clearInterval(timer);
    ended = true;
    pause.hidden = true;
    // The step that failed, now that the site answers again.
    const progress = saved ? await call('clientfence/pro_install_progress').catch(() => null) : null;
    show(progress?.error ? progress.step : step, true);
    error.textContent = e?.message || String(e);
    error.hidden = false;
    buttons.forEach((b) => { b.disabled = false; });
  }
}

if (card) {
  const form = page.querySelector('[data-cf-pro-key-form]');
  form?.addEventListener('submit', (event) => {
    event.preventDefault();
    install(form.elements.key.value.trim(), [...form.querySelectorAll('button[type="submit"]')]);
  });
  page.querySelectorAll('[data-cf-pro-install]').forEach((button) => {
    button.addEventListener('click', () => install(null, [button]));
  });
}
