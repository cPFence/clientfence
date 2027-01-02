/**
 * The cart page (mod_cart_index.html.twig): remove an item, apply or remove the promo code (the
 * page reloads with the cart's new totals) and place the order, then the payment page (online
 * methods) or the invoice (manual methods); without an invoice, the new service.
 */
import { api, errorText, fill, readJson } from './store-utils.js';

export default function initCart(root) {
  const data = readJson(root, '[data-bf-cart-data]');
  const t = data.texts ?? {};
  const fail = (error) => ClientFence.message(errorText(error), 'error');

  root.querySelectorAll('[data-bf-cart-remove]').forEach((button) => button.addEventListener('click', () => {
    if (window.confirm(fill(t.remove, { item: button.dataset.title }))) {
      api('guest', 'cart/remove_item', { id: button.dataset.bfCartRemove }).then(() => window.location.reload(), fail);
    }
  }));

  const promoForm = root.querySelector('[data-bf-cart-promo]');
  promoForm?.addEventListener('submit', (event) => {
    event.preventDefault();
    const input = event.target.elements.promocode;
    if (input.reportValidity()) {
      api('guest', 'cart/apply_promo', { promocode: input.value.trim() }).then(() => window.location.reload(), fail);
    }
  });
  // A store link's ?promo= code is applied once through the box; the address loses it so a reload or removal does not re-apply it.
  if (promoForm?.hasAttribute('data-bf-cart-promo-auto')) {
    window.history.replaceState(null, '', window.location.pathname);
    promoForm.dispatchEvent(new Event('submit', { cancelable: true }));
  }
  root.querySelector('[data-bf-cart-promo-remove]')?.addEventListener('click', () => {
    api('guest', 'cart/remove_promo').then(() => window.location.reload(), fail);
  });

  const checkout = root.querySelector('[data-bf-cart-checkout]');
  // The button shows what the chosen method takes, its gateway fee included.
  const payButton = checkout?.querySelector('[data-bf-cart-pay]');
  const labels = JSON.parse(payButton?.dataset.labels || '{}');
  const dueOut = root.querySelector('[data-bf-cart-due]');
  const dues = JSON.parse(dueOut?.dataset.dues || '{}');
  const feeLine = root.querySelector('[data-bf-fee-line]');
  const fees = JSON.parse(feeLine?.dataset.fees || '{}');
  const showMethod = (id) => {
    const key = `m${id}`;
    if (labels[key]) {
      payButton.textContent = labels[key];
    }
    if (dues[key]) {
      dueOut.textContent = dues[key];
    }
    if (feeLine) {
      feeLine.hidden = !fees[key];
      feeLine.firstElementChild.textContent = fees[key]?.label ?? '';
      feeLine.lastElementChild.textContent = fees[key]?.amount ?? '';
    }
  };
  root.querySelector('[data-bf-pay-list]')?.addEventListener('change', (event) => showMethod(event.target.value));
  // Back after a new country changed the tax (below): the chosen method, if still offered, and the new total.
  if (dueOut && new URLSearchParams(window.location.search).has('gateway')) {
    window.history.replaceState(null, '', window.location.pathname);
    showMethod(root.querySelector('[data-bf-pay-list] input:checked')?.value);
    ClientFence.message(fill(t.totalChanged, { amount: dueOut.textContent }), 'info');
  }
  checkout?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const pay = checkout.querySelector('[data-bf-cart-pay]');
    // CF-239: the registrant details a domain in the cart needs, which the profile lacks (partials/registrant_fields).
    const registrant = [...root.querySelectorAll('[data-cf-registrant] [name]')];
    const invalid = [...registrant, ...checkout.querySelectorAll('input')].find((input) => !input.checkValidity());
    if (invalid) {
      invalid.reportValidity();
      return;
    }
    const method = root.querySelector('[data-bf-pay-list] input:checked');
    pay.disabled = true;
    try {
      if (registrant.length) {
        const saved = Object.fromEntries(registrant.map((input) => [input.name, input.value.trim()]));
        await api('client', 'profile/update', saved);
        // A new country can change the tax (as checkout.js compares it): the page then shows the new total and fees, then Pay again.
        if ('country' in saved) {
          const tax = await api('client', 'clientfence/tax');
          // The rate matters even with inclusive prices: taxable gateway fees still add it.
          if (tax.rate !== data.tax.rate || tax.deduct !== data.tax.deduct) {
            window.location.assign(`${window.location.pathname}?${new URLSearchParams({ gateway: method?.value ?? '' })}`);
            return;
          }
        }
      }
      const order = method ? { gateway_id: method.value } : {};
      // CF-1074: the ticked terms box goes with the order.
      if (checkout.querySelector('#bf-tos')?.checked) {
        order.terms = 1;
      }
      const result = await api('client', 'cart/checkout', order);
      if (result?.redirect) {
        window.location.assign(result.redirect);
      } else if (result?.invoice_hash && method && method.dataset.manual !== '1') {
        window.location.assign(`${data.urls.banklink}/${result.invoice_hash}/${method.value}`);
      } else if (result?.invoice_hash) {
        window.location.assign(`${data.urls.invoice}/${result.invoice_hash}`);
      } else {
        window.location.assign(`${data.urls.service}/${result?.order_id ?? ''}`);
      }
    } catch (error) {
      pay.disabled = false;
      ClientFence.message(fill(t.failed, { error: errorText(error) }), 'error');
    }
  });
}
