<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Invoice\Controller;

use ClientFence\InformationException;
use Symfony\Component\HttpFoundation\Response;

class Client implements \ClientFence\InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function register(\ClientFence\App &$app): void
    {
        $app->get('/invoice', 'get_invoices', [], static::class);
        $app->post('/invoice', 'get_invoices', [], static::class);
        // ClientFence: the account statement and its PDF (Statement.php), before /invoice/:hash.
        $app->get('/invoice/statement', 'get_statement', [], static::class);
        $app->get('/invoice/statement/pdf', 'get_statement_pdf', [], static::class);
        // ClientFence: the client's quotes, and a quote by its link (Quotes.php).
        $app->get('/invoice/quotes', 'get_quotes', [], static::class);
        $app->get('/quote/:hash', 'get_quote', ['hash' => '[a-f0-9]{40}'], static::class);
        $app->get('/quote/:hash/pdf', 'get_quote_pdf', ['hash' => '[a-f0-9]{40}'], static::class);
        $app->get('/invoice/:hash', 'get_invoice', ['hash' => '[a-z0-9]+'], static::class);
        $app->post('/invoice/:hash', 'get_invoice', ['hash' => '[a-z0-9]+'], static::class);
        $app->get('/invoice/print/:hash', 'get_invoice_print', ['hash' => '[a-z0-9]+'], static::class);
        $app->post('/invoice/print/:hash', 'get_invoice_print', ['hash' => '[a-z0-9]+'], static::class);
        $app->get('/invoice/banklink/:hash/:id', 'get_banklink', ['id' => '[0-9]+', 'hash' => '[a-z0-9]+'], static::class);
        $app->get('/invoice/thank-you/:hash', 'get_thankyoupage', ['hash' => '[a-z0-9]+'], static::class);
        $app->post('/invoice/thank-you/:hash', 'get_thankyoupage', ['hash' => '[a-z0-9]+'], static::class);
        $app->get('/invoice/pdf/:hash', 'get_pdf', ['hash' => '[a-z0-9]+'], static::class);
        // ClientFence: a payment receipt (Receipts.php), linked from its support ticket.
        $app->get('/receipt/:id', 'get_receipt', ['id' => '[a-f0-9]{32}'], static::class);
        // ClientFence: the client's saved cards (SavedCards.php).
        $app->get('/payment-methods', 'get_payment_methods', [], static::class);
        // ClientFence: saving a PayPal account (Invoice/SavedCards.php): on the Payment methods page, or while paying.
        $app->get('/payment-methods/paypal', 'get_paypal_save', [], static::class);
        $app->get('/payment-methods/paypal/saved', 'get_paypal_saved', [], static::class);
        $app->get('/invoice/paypal-save/:hash', 'get_invoice_paypal_save', ['hash' => '[a-z0-9]+'], static::class);
        $app->get('/invoice/paypal-paid', 'get_invoice_paypal_paid', [], static::class);
        // ClientFence: PayPal Auto-Pay billing agreements (Payment_Adapter_PayPalAutoPay), the same ways.
        $app->get('/payment-methods/paypal-autopay', 'get_autopay_save', [], static::class);
        $app->get('/payment-methods/paypal-autopay/saved', 'get_autopay_saved', [], static::class);
        $app->get('/invoice/paypal-autopay/:hash', 'get_invoice_autopay', ['hash' => '[a-z0-9]+'], static::class);
        $app->get('/invoice/paypal-autopay-paid', 'get_invoice_autopay_paid', [], static::class);
        // ClientFence: PayTabs (Payment_Adapter_PayTabs), the same ways; PayTabs' notices of payments go to ipn.php.
        $app->get('/payment-methods/paytabs', 'get_paytabs_save', [], static::class);
        $app->get('/payment-methods/paytabs/saved', 'get_paytabs_saved', [], static::class);
        $app->post('/payment-methods/paytabs/saved', 'get_paytabs_saved', [], static::class);
        $app->get('/invoice/paytabs/:hash', 'get_invoice_paytabs', ['hash' => '[a-z0-9]+'], static::class);
        $app->get('/invoice/paytabs-paid', 'get_invoice_paytabs_paid', [], static::class);
        $app->post('/invoice/paytabs-paid', 'get_invoice_paytabs_paid', [], static::class);
        // ClientFence: eWAY (Payment_Adapter_Eway), the same ways; eWAY sends no notices, its return carries the AccessCode.
        $app->get('/payment-methods/eway', 'get_eway_save', [], static::class);
        $app->get('/payment-methods/eway/saved', 'get_eway_saved', [], static::class);
        $app->get('/invoice/eway/:hash', 'get_invoice_eway', ['hash' => '[a-z0-9]+'], static::class);
        $app->get('/invoice/eway-paid', 'get_invoice_eway_paid', [], static::class);
        // ClientFence: GoCardless Direct Debits (Payment_Adapter_GoCardless), the same ways; its webhooks go to ipn.php.
        $app->get('/payment-methods/gocardless', 'get_gocardless_save', [], static::class);
        $app->get('/payment-methods/gocardless/saved', 'get_gocardless_saved', [], static::class);
        $app->get('/invoice/gocardless/:hash', 'get_invoice_gocardless', ['hash' => '[a-z0-9]+'], static::class);
        $app->get('/invoice/gocardless-paid', 'get_invoice_gocardless_paid', [], static::class);
        // ClientFence: Mollie (Payment_Adapter_Mollie), the same ways; Mollie's webhooks go to ipn.php, its return carries our reference.
        $app->get('/payment-methods/mollie', 'get_mollie_save', [], static::class);
        $app->get('/payment-methods/mollie/saved', 'get_mollie_saved', [], static::class);
        $app->get('/invoice/mollie/:hash', 'get_invoice_mollie', ['hash' => '[a-z0-9]+'], static::class);
        $app->get('/invoice/mollie-paid', 'get_invoice_mollie_paid', [], static::class);
        // ClientFence: CCAvenue (Payment_Adapter_CCAvenue) posts its encrypted result here, on a short address with no query.
        $app->post('/invoice/ccavenue-paid/:id', 'get_invoice_ccavenue_paid', ['id' => '[0-9]+'], static::class);
    }

    /** ClientFence: sends the account owner to GoCardless to set up a Direct Debit without paying; ?next= is where they go after. */
    public function get_gocardless_save(\ClientFence\App $app): Response
    {
        $clientId = $this->ownerSignedIn();
        $adapter = \ClientFence\Mod\Invoice\SavedCards::gocardless($this->di);
        if ($adapter === null || !$adapter->option('save_only')) {
            throw new InformationException('Setting up a Direct Debit with GoCardless is not available.');
        }
        $next = (string) $app->getRequest()->query->get('next', '');
        $next = preg_match('#^order/service/manage/\d+$#', $next) === 1 ? $next : 'payment-methods';

        return $app->redirectUrl($adapter->cardSetup($clientId, (string) $this->di['url']->link('payment-methods/gocardless/saved', ['next' => $next])));
    }

    /** ClientFence: back from GoCardless (without the session cookie): keeps the Direct Debit for the client its set-up names. */
    public function get_gocardless_saved(\ClientFence\App $app): Response
    {
        $this->keepSessionCookie();
        $adapter = \ClientFence\Mod\Invoice\SavedCards::gocardless($this->di) ?? throw new InformationException('Your Direct Debit was not set up. Please try again.');
        $adapter->mandateSaved((string) $app->getRequest()->query->get('br', ''));
        $next = (string) $app->getRequest()->query->get('next', '');

        return $this->movesOn(preg_match('#^order/service/manage/\d+$#', $next) === 1 ? $next : 'payment-methods');
    }

    /** ClientFence: sets up a Direct Debit on GoCardless' page for the signed-in owner of an unpaid invoice, which it then pays. */
    public function get_invoice_gocardless(\ClientFence\App $app, $hash): Response
    {
        $clientId = $this->ownerSignedIn();
        // ClientFence core patch: these payment pages take only an issued invoice (approved = 1): a draft is not the client's yet.
        // ClientFence core patch: and on a site that keeps its records apart, that site's invoices only (ClientFence\Site::recordScope()).
        $invoice = $this->di['db']->findOne('Invoice', 'hash = ? AND client_id = ? AND approved = 1 AND status = ?', [(string) $hash, $clientId, \Model_Invoice::STATUS_UNPAID]);
        if (!$invoice instanceof \Model_Invoice || !\ClientFence\Site::recordInScope($this->di, 'invoice', (int) $invoice->id)) {
            return $app->redirect('invoice');
        }
        $adapter = \ClientFence\Mod\Invoice\SavedCards::gocardless($this->di, \ClientFence\Site::forRecord($this->di, 'invoice', (int) $invoice->id)) ?? throw new InformationException('GoCardless is not available.');
        // A payment still clearing: a new one would pay twice.
        if (\ClientFence\Mod\Invoice\PendingPayments::forInvoice($this->di, (int) $invoice->id) !== null) {
            return $app->redirect('invoice/' . $invoice->hash);
        }

        // ClientFence core patch: a method the invoice's site offers only (offered()).
        if (!$this->offered($invoice, $adapter->gatewayId())) {
            return $app->redirect('invoice/' . $invoice->hash);
        }
        // A stale payment page of this method: its fee comes back on the invoice before the payment is set up (GatewayFees.php).
        \ClientFence\Mod\Invoice\GatewayFees::apply($this->di, $invoice, $adapter->gatewayId());
        return $app->redirectUrl($adapter->checkout($invoice));
    }

    /** ClientFence: back from GoCardless (without the session cookie): keeps the Direct Debit and starts collecting the invoice of the hash it set up for. */
    public function get_invoice_gocardless_paid(\ClientFence\App $app): Response
    {
        $this->keepSessionCookie();
        $invoice = $this->di['db']->findOne('Invoice', 'hash = ?', [(string) $app->getRequest()->query->get('hash', '')]);
        if (!$invoice instanceof \Model_Invoice) {
            return $this->movesOn('payment-methods');
        }
        $adapter = \ClientFence\Mod\Invoice\SavedCards::started($this->di, \Payment_Adapter_GoCardless::class, $invoice, $this->chosenGateway($app)) ?? throw new InformationException('Your Direct Debit was not set up. Please try again.');
        [, $invoiceId] = $adapter->mandateSaved((string) $app->getRequest()->query->get('br', ''));
        // The invoice's hash came with the return address: a set-up naming another invoice is never answered with its link.
        if ($invoiceId !== (int) $invoice->id) {
            return $this->movesOn('payment-methods');
        }
        // As the client's "Pay now": no automatic try is counted, and a payment already clearing is not doubled.
        $paid = \ClientFence\Mod\Invoice\SavedCards::charge($this->di, $invoice, $adapter, true, true, started: true)['paid'];

        return $this->movesOn(($paid ? 'invoice/thank-you/' : 'invoice/') . $invoice->hash);
    }

    /** ClientFence: sends the account owner to Mollie to save a card or PayPal account without paying; ?next= is where they go after. */
    public function get_mollie_save(\ClientFence\App $app): Response
    {
        $clientId = $this->ownerSignedIn();
        $adapter = \ClientFence\Mod\Invoice\SavedCards::mollie($this->di);
        if ($adapter === null || !$adapter->option('save_only')) {
            throw new InformationException('Saving a payment method with Mollie is not available.');
        }
        $next = (string) $app->getRequest()->query->get('next', '');
        $next = preg_match('#^order/service/manage/\d+$#', $next) === 1 ? $next : 'payment-methods';

        return $app->redirectUrl($adapter->cardSetup($clientId, (string) $this->di['url']->link('payment-methods/mollie/saved', ['next' => $next])));
    }

    /** ClientFence: back from Mollie (without the session cookie): keeps the method for the client its setup names. */
    public function get_mollie_saved(\ClientFence\App $app): Response
    {
        return $this->methodSaved($app, __trans('Your payment method was not saved. You can try again.'), function () use ($app): void {
            $adapter = \ClientFence\Mod\Invoice\SavedCards::mollie($this->di) ?? throw new InformationException('Your payment method was not saved. Please try again.');
            $adapter->cardSaved((string) $app->getRequest()->query->get('ref', ''));
        });
    }

    /** ClientFence: pays an unpaid invoice on Mollie's page: saving the method for its signed-in owner, or once (?once=1, always with saved methods off). */
    public function get_invoice_mollie(\ClientFence\App $app, $hash): Response
    {
        $invoice = $this->di['db']->findOne('Invoice', 'hash = ? AND approved = 1 AND status = ?', [(string) $hash, \Model_Invoice::STATUS_UNPAID]);
        if (!$invoice instanceof \Model_Invoice || !\ClientFence\Site::recordInScope($this->di, 'invoice', (int) $invoice->id)) {
            return $app->redirect('invoice');
        }
        $adapter = \ClientFence\Mod\Invoice\SavedCards::mollie($this->di, false, \ClientFence\Site::forRecord($this->di, 'invoice', (int) $invoice->id), $this->chosenGateway($app)) ?? throw new InformationException('Mollie is not available.');
        $saving = $adapter->option('saved_methods') && \ClientFence\Mod\Invoice\SavedCards::saves($this->di, $invoice, 'Mollie', $adapter->gatewayId());
        $once = !$saving || (string) $app->getRequest()->query->get('once', '') === '1';
        if ($once && $saving && !$adapter->option('pay_once')) {
            throw new InformationException('Mollie is not available.');
        }
        if (!$once && (int) $invoice->client_id !== $this->ownerSignedIn()) {
            return $app->redirect('invoice');
        }
        // A payment still clearing (a SEPA Direct Debit of the saved method): a new payment would pay twice.
        if (\ClientFence\Mod\Invoice\PendingPayments::forInvoice($this->di, (int) $invoice->id) !== null) {
            return $app->redirect('invoice/' . $invoice->hash);
        }

        // ClientFence core patch: a method the invoice's site offers only (offered()).
        if (!$this->offered($invoice, $adapter->gatewayId())) {
            return $app->redirect('invoice/' . $invoice->hash);
        }
        // A stale payment page of this method: its fee comes back on the invoice before the payment is set up (GatewayFees.php).
        \ClientFence\Mod\Invoice\GatewayFees::apply($this->di, $invoice, $adapter->gatewayId());
        return $app->redirectUrl($adapter->checkout($invoice, !$once));
    }

    /** ClientFence: back from Mollie (without the session cookie): records the payment our reference names and shows the invoice of the hash. */
    public function get_invoice_mollie_paid(\ClientFence\App $app): Response
    {
        $this->keepSessionCookie();
        $invoice = $this->di['db']->findOne('Invoice', 'hash = ?', [(string) $app->getRequest()->query->get('hash', '')]);
        if (!$invoice instanceof \Model_Invoice) {
            return $this->movesOn('invoice');
        }
        $adapter = \ClientFence\Mod\Invoice\SavedCards::started($this->di, \Payment_Adapter_Mollie::class, $invoice, $this->chosenGateway($app));
        if ($adapter === null || ($paymentId = $adapter->paymentOf((string) $app->getRequest()->query->get('ref', ''))) === '') {
            return $this->movesOn('invoice');
        }
        try {
            $this->di['mod_service']('Invoice', 'Transaction')->createAndProcess([
                'invoice_id' => (int) $invoice->id,
                'gateway_id' => $adapter->gatewayId(),
                'source' => 'mollie_return',
                'get' => ['mollie_payment' => $paymentId],
            ]);
        } catch (\Payment_Exception) {
            // Not ours or not readable: the error stays on the transaction, the client sees the invoice.
        }
        $paid = $this->di['dbal']->fetchOne('SELECT status FROM invoice WHERE id = ?', [(int) $invoice->id]) === \Model_Invoice::STATUS_PAID;

        return $this->movesOn(($paid ? 'invoice/thank-you/' : 'invoice/') . $invoice->hash);
    }

    /** ClientFence: sends the account owner to eWAY to save a card without paying; ?next= is where they go after. */
    public function get_eway_save(\ClientFence\App $app): Response
    {
        $clientId = $this->ownerSignedIn();
        $adapter = \ClientFence\Mod\Invoice\SavedCards::eway($this->di);
        if ($adapter === null || !$adapter->option('save_only')) {
            throw new InformationException('Saving a card with eWAY is not available.');
        }
        $next = (string) $app->getRequest()->query->get('next', '');
        $next = preg_match('#^order/service/manage/\d+$#', $next) === 1 ? $next : 'payment-methods';

        return $app->redirectUrl($adapter->cardSetup($clientId, (string) $this->di['url']->link('payment-methods/eway/saved', ['next' => $next])));
    }

    /** ClientFence: back from eWAY (without the session cookie): keeps the card for the client its setup names. */
    public function get_eway_saved(\ClientFence\App $app): Response
    {
        return $this->methodSaved($app, __trans('Your card was not saved. You can try again.'), function () use ($app): void {
            $adapter = \ClientFence\Mod\Invoice\SavedCards::eway($this->di) ?? throw new InformationException('Your card was not saved. Please try again.');
            $adapter->cardSaved((string) $app->getRequest()->query->get('AccessCode', ''));
        });
    }

    /** ClientFence: pays an unpaid invoice on eWAY's page: saving the card for its signed-in owner, or once (?once=1, always with saved cards off). */
    public function get_invoice_eway(\ClientFence\App $app, $hash): Response
    {
        $invoice = $this->di['db']->findOne('Invoice', 'hash = ? AND approved = 1 AND status = ?', [(string) $hash, \Model_Invoice::STATUS_UNPAID]);
        if (!$invoice instanceof \Model_Invoice || !\ClientFence\Site::recordInScope($this->di, 'invoice', (int) $invoice->id)) {
            return $app->redirect('invoice');
        }
        $adapter = \ClientFence\Mod\Invoice\SavedCards::eway($this->di, false, \ClientFence\Site::forRecord($this->di, 'invoice', (int) $invoice->id), $this->chosenGateway($app)) ?? throw new InformationException('eWAY is not available.');
        $saving = $adapter->option('saved_methods') && \ClientFence\Mod\Invoice\SavedCards::saves($this->di, $invoice, 'Eway', $adapter->gatewayId());
        $once = !$saving || (string) $app->getRequest()->query->get('once', '') === '1';
        if ($once && $saving && !$adapter->option('pay_once')) {
            throw new InformationException('eWAY is not available.');
        }
        if (!$once && (int) $invoice->client_id !== $this->ownerSignedIn()) {
            return $app->redirect('invoice');
        }
        // A charge of the saved card not recorded yet: a new payment would pay twice.
        if (\ClientFence\Mod\Invoice\PendingPayments::forInvoice($this->di, (int) $invoice->id) !== null) {
            return $app->redirect('invoice/' . $invoice->hash);
        }

        // ClientFence core patch: a method the invoice's site offers only (offered()).
        if (!$this->offered($invoice, $adapter->gatewayId())) {
            return $app->redirect('invoice/' . $invoice->hash);
        }
        // A stale payment page of this method: its fee comes back on the invoice before the payment is set up (GatewayFees.php).
        \ClientFence\Mod\Invoice\GatewayFees::apply($this->di, $invoice, $adapter->gatewayId());
        return $app->redirectUrl($adapter->checkout($invoice, !$once));
    }

    /** ClientFence: back from eWAY (without the session cookie): records the payment of its AccessCode and shows the invoice of the hash. */
    public function get_invoice_eway_paid(\ClientFence\App $app): Response
    {
        $this->keepSessionCookie();
        $invoice = $this->di['db']->findOne('Invoice', 'hash = ?', [(string) $app->getRequest()->query->get('hash', '')]);
        if (!$invoice instanceof \Model_Invoice) {
            return $this->movesOn('invoice');
        }
        $adapter = \ClientFence\Mod\Invoice\SavedCards::started($this->di, \Payment_Adapter_Eway::class, $invoice, $this->chosenGateway($app));
        if ($adapter === null) {
            return $this->movesOn('invoice');
        }
        try {
            $this->di['mod_service']('Invoice', 'Transaction')->createAndProcess([
                'invoice_id' => (int) $invoice->id,
                'gateway_id' => $adapter->gatewayId(),
                'source' => 'eway_return',
                'get' => ['AccessCode' => (string) $app->getRequest()->query->get('AccessCode', '')],
            ]);
        } catch (\Payment_Exception) {
            // Nothing paid (the client cancelled at eWAY): the error stays on the transaction, the client sees the invoice.
        }
        $paid = $this->di['dbal']->fetchOne('SELECT status FROM invoice WHERE id = ?', [(int) $invoice->id]) === \Model_Invoice::STATUS_PAID;

        return $this->movesOn(($paid ? 'invoice/thank-you/' : 'invoice/') . $invoice->hash);
    }

    /** ClientFence: sends the account owner to PayTabs to save a card without paying; ?next= is where they go after. */
    public function get_paytabs_save(\ClientFence\App $app): Response
    {
        $clientId = $this->ownerSignedIn();
        $adapter = \ClientFence\Mod\Invoice\SavedCards::paytabs($this->di);
        if ($adapter === null || !$adapter->option('save_only')) {
            throw new InformationException('Saving a card with PayTabs is not available.');
        }
        $next = (string) $app->getRequest()->query->get('next', '');
        $next = preg_match('#^order/service/manage/\d+$#', $next) === 1 ? $next : 'payment-methods';

        return $app->redirectUrl($adapter->cardSetup($clientId, (string) $this->di['url']->link('payment-methods/paytabs/saved', ['next' => $next])));
    }

    /** ClientFence: back from PayTabs (without the session cookie): keeps the card for the client its check names. */
    public function get_paytabs_saved(\ClientFence\App $app): Response
    {
        return $this->methodSaved($app, __trans('Your card was not saved. You can try again.'), function () use ($app): void {
            $adapter = \ClientFence\Mod\Invoice\SavedCards::paytabs($this->di) ?? throw new InformationException('Your card was not saved. Please try again.');
            $adapter->cardSaved((string) $app->getRequest()->request->get('tranRef', ''), (string) $app->getRequest()->query->get('cart', ''));
        });
    }

    /**
     * ClientFence: back from saving a method on a provider's page (CF-468): a cancel or a refusal there takes the client back
     * where they started (Payment methods, or the free order's page) with $failed; the provider's reason goes to the log.
     */
    private function methodSaved(\ClientFence\App $app, string $failed, callable $save): Response
    {
        $this->keepSessionCookie();
        $next = (string) $app->getRequest()->query->get('next', '');
        $next = preg_match('#^order/service/manage/\d+$#', $next) === 1 ? $next : 'payment-methods';
        try {
            $save();
        } catch (InformationException|\Payment_Exception $e) {
            $this->di['logger']->warning('Payment method not saved: %s', $e->getMessage());

            return $this->movesOn($next, $failed);
        }

        return $this->movesOn($next);
    }

    /** ClientFence: pays an unpaid invoice on PayTabs' page: saving the card for its signed-in owner, or once (?once=1, always with saved cards off). */
    public function get_invoice_paytabs(\ClientFence\App $app, $hash): Response
    {
        $invoice = $this->di['db']->findOne('Invoice', 'hash = ? AND approved = 1 AND status = ?', [(string) $hash, \Model_Invoice::STATUS_UNPAID]);
        if (!$invoice instanceof \Model_Invoice || !\ClientFence\Site::recordInScope($this->di, 'invoice', (int) $invoice->id)) {
            return $app->redirect('invoice');
        }
        $adapter = \ClientFence\Mod\Invoice\SavedCards::paytabs($this->di, false, \ClientFence\Site::forRecord($this->di, 'invoice', (int) $invoice->id), $this->chosenGateway($app)) ?? throw new InformationException('PayTabs is not available.');
        $saving = $adapter->option('saved_methods') && \ClientFence\Mod\Invoice\SavedCards::saves($this->di, $invoice, 'PayTabs', $adapter->gatewayId());
        $once = !$saving || (string) $app->getRequest()->query->get('once', '') === '1';
        if ($once && $saving && !$adapter->option('pay_once')) {
            throw new InformationException('PayTabs is not available.');
        }
        if (!$once && (int) $invoice->client_id !== $this->ownerSignedIn()) {
            return $app->redirect('invoice');
        }
        // A payment still clearing (PayTabs holding a charge of the saved card): a new payment would pay twice.
        if (\ClientFence\Mod\Invoice\PendingPayments::forInvoice($this->di, (int) $invoice->id) !== null) {
            return $app->redirect('invoice/' . $invoice->hash);
        }

        // ClientFence core patch: a method the invoice's site offers only (offered()).
        if (!$this->offered($invoice, $adapter->gatewayId())) {
            return $app->redirect('invoice/' . $invoice->hash);
        }
        // A stale payment page of this method: its fee comes back on the invoice before the payment is set up (GatewayFees.php).
        \ClientFence\Mod\Invoice\GatewayFees::apply($this->di, $invoice, $adapter->gatewayId());
        return $app->redirectUrl($adapter->checkout($invoice, !$once));
    }

    /** ClientFence: back from PayTabs (without the session cookie): records the payment of the cart it names, for that invoice's hash only. */
    public function get_invoice_paytabs_paid(\ClientFence\App $app): Response
    {
        $this->keepSessionCookie();
        $cart = (string) $app->getRequest()->query->get('cart', '');
        // The invoice's hash came with the return address: a cart naming another invoice is never answered with its link.
        $invoice = preg_match('/^cf-invoice-(\d+)-/', $cart, $match) === 1
            ? $this->di['db']->findOne('Invoice', 'id = ? AND hash = ?', [(int) $match[1], (string) $app->getRequest()->query->get('hash', '')])
            : null;
        if (!$invoice instanceof \Model_Invoice) {
            return $this->movesOn('invoice');
        }
        $adapter = \ClientFence\Mod\Invoice\SavedCards::started($this->di, \Payment_Adapter_PayTabs::class, $invoice, $this->chosenGateway($app));
        if ($adapter === null) {
            return $this->movesOn('invoice');
        }
        try {
            $this->di['mod_service']('Invoice', 'Transaction')->createAndProcess([
                'invoice_id' => (int) $invoice->id,
                'gateway_id' => $adapter->gatewayId(),
                'source' => 'paytabs_return',
                'get' => ['cart' => $cart],
                'post' => array_filter(['tranRef' => (string) $app->getRequest()->request->get('tranRef', '')]),
            ]);
        } catch (\Payment_Exception) {
            // Nothing paid (the client cancelled at PayTabs): the error stays on the transaction, the client sees the invoice.
        }
        $paid = $this->di['dbal']->fetchOne('SELECT status FROM invoice WHERE id = ?', [(int) $invoice->id]) === \Model_Invoice::STATUS_PAID;

        return $this->movesOn(($paid ? 'invoice/thank-you/' : 'invoice/') . $invoice->hash);
    }

    /** ClientFence: back from CCAvenue (without the session cookie): records the payment of the order its encrypted result names. */
    public function get_invoice_ccavenue_paid(\ClientFence\App $app, $id): Response
    {
        $this->keepSessionCookie();
        // Also one turned off since the payment started, as SavedCards::started().
        $gateway = $this->di['db']->findOne('PayGateway', 'id = ? AND gateway = ?', [(int) $id, 'CCAvenue']);
        $adapter = $gateway instanceof \Model_PayGateway ? $this->di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($gateway) : null;
        $encResp = (string) $app->getRequest()->request->get('encResp', '');
        [$invoiceId, $trackingId] = ($adapter instanceof \Payment_Adapter_CCAvenue ? $adapter->returnedOrder($encResp) : null) ?? [0, ''];
        $invoice = $invoiceId === 0 ? null : $this->di['db']->load('Invoice', $invoiceId);
        if (!$invoice instanceof \Model_Invoice) {
            return $this->movesOn('invoice');
        }
        try {
            $this->di['mod_service']('Invoice', 'Transaction')->createAndProcess([
                'invoice_id' => (int) $invoice->id,
                'gateway_id' => (int) $gateway->id,
                'source' => 'ccavenue_return',
                'post' => ['encResp' => $encResp],
            ]);
        } catch (\Payment_Exception) {
            // Nothing paid (cancelled or failed at CCAvenue): the error stays on the transaction, the client sees the invoice.
        }
        // The return's encryption can be altered without the key: only an order CCAvenue's Status API matched (its
        // ccavenue row) shows its invoice, so an altered return never reveals another client's invoice link.
        if ($trackingId === '' || $this->di['dbal']->fetchOne("SELECT id FROM `transaction` WHERE invoice_id = ? AND type = 'ccavenue' AND txn_id = ? LIMIT 1", [(int) $invoice->id, $trackingId]) === false) {
            return $this->movesOn('invoice');
        }
        $paid = $this->di['dbal']->fetchOne('SELECT status FROM invoice WHERE id = ?', [(int) $invoice->id]) === \Model_Invoice::STATUS_PAID;

        return $this->movesOn(($paid ? 'invoice/thank-you/' : 'invoice/') . $invoice->hash);
    }

    /** ClientFence: sends the account owner to PayPal to agree to automatic payments; ?next= is where they go after. */
    public function get_autopay_save(\ClientFence\App $app): Response
    {
        $this->ownerSignedIn();
        $adapter = \ClientFence\Mod\Invoice\SavedCards::autopay($this->di);
        if ($adapter === null || !$adapter->option('save_only')) {
            throw new InformationException('Automatic payments with PayPal are not available.');
        }
        $next = (string) $app->getRequest()->query->get('next', '');
        $next = preg_match('#^order/service/manage/\d+$#', $next) === 1 ? $next : 'payment-methods';
        $setup = $adapter->agreementSetup((int) $this->di['session']->get('client_id'), (string) $this->di['url']->link('payment-methods/paypal-autopay/saved'), (string) $this->di['url']->link($next));
        $this->paypalBind($setup['token'], ['client' => (int) $this->di['session']->get('client_id'), 'next' => $next]);

        return $app->redirectUrl($setup['url']);
    }

    /** ClientFence: back from PayPal: keeps the agreement for the client who started it, in this browser. */
    public function get_autopay_saved(\ClientFence\App $app): Response
    {
        $this->keepSessionCookie();
        $token = (string) $app->getRequest()->query->get('token');
        $flow = $this->paypalFlow($token);
        $adapter = \ClientFence\Mod\Invoice\SavedCards::autopay($this->di);
        if ($flow === null || $adapter === null) {
            throw new InformationException('Automatic payments were not set up. Please try again.');
        }
        $adapter->agreementSaved((int) $flow['client'], $token);
        $this->di['cache']->deleteItem(self::paypalKey($token));

        return $this->movesOn((string) $flow['next']);
    }

    /** ClientFence: pays an unpaid invoice at PayPal: with a billing agreement for its signed-in owner, or once (?once=1, always with automatic payments off). */
    public function get_invoice_autopay(\ClientFence\App $app, $hash): Response
    {
        $invoice = $this->di['db']->findOne('Invoice', 'hash = ? AND approved = 1 AND status = ?', [(string) $hash, \Model_Invoice::STATUS_UNPAID]);
        if (!$invoice instanceof \Model_Invoice || !\ClientFence\Site::recordInScope($this->di, 'invoice', (int) $invoice->id)) {
            return $app->redirect('invoice');
        }
        $adapter = \ClientFence\Mod\Invoice\SavedCards::autopay($this->di, false, \ClientFence\Site::forRecord($this->di, 'invoice', (int) $invoice->id), $this->chosenGateway($app)) ?? throw new InformationException('PayPal is not available.');
        $saving = $adapter->option('saved_methods') && \ClientFence\Mod\Invoice\SavedCards::saves($this->di, $invoice, 'PayPalAutoPay', $adapter->gatewayId());
        $once = !$saving || (string) $app->getRequest()->query->get('once', '') === '1';
        if ($once && $saving && !$adapter->option('pay_once')) {
            throw new InformationException('PayPal is not available.');
        }
        if (!$once && (int) $invoice->client_id !== $this->ownerSignedIn()) {
            return $app->redirect('invoice');
        }
        // A payment still clearing: a new one would pay twice.
        if (\ClientFence\Mod\Invoice\PendingPayments::forInvoice($this->di, (int) $invoice->id) !== null) {
            return $app->redirect('invoice/' . $invoice->hash);
        }
        // ClientFence core patch: a method the invoice's site offers only (offered()).
        if (!$this->offered($invoice, $adapter->gatewayId())) {
            return $app->redirect('invoice/' . $invoice->hash);
        }
        // A stale payment page of this method: its fee comes back on the invoice before the payment is set up (GatewayFees.php).
        \ClientFence\Mod\Invoice\GatewayFees::apply($this->di, $invoice, $adapter->gatewayId());
        $checkout = $adapter->checkout($invoice, !$once, (string) $this->di['url']->link('invoice/paypal-autopay-paid'), (string) $this->di['url']->link('invoice/' . $invoice->hash));
        $this->paypalBind($checkout['token'], ['invoice' => (int) $invoice->id, 'gateway' => $adapter->gatewayId()]);

        return $app->redirectUrl($checkout['url']);
    }

    /** ClientFence: back from PayPal: takes the approved payment, records it and keeps the agreement. */
    public function get_invoice_autopay_paid(\ClientFence\App $app): Response
    {
        $this->keepSessionCookie();
        $token = (string) $app->getRequest()->query->get('token');
        $flow = $this->paypalFlow($token);
        if ($flow === null) {
            return $this->movesOn('invoice');
        }
        $invoice = $this->di['db']->getExistingModelById('Invoice', (int) $flow['invoice'], 'Invoice not found');
        $adapter = \ClientFence\Mod\Invoice\SavedCards::started($this->di, \Payment_Adapter_PayPalAutoPay::class, $invoice, (int) ($flow['gateway'] ?? 0));
        if ($adapter === null) {
            return $this->movesOn('invoice');
        }
        // Paid another way meanwhile: the approved checkout is left to expire, never taken as well.
        if ($invoice->status !== \Model_Invoice::STATUS_UNPAID) {
            $this->di['cache']->deleteItem(self::paypalKey($token));

            return $this->movesOn('invoice/' . $invoice->hash);
        }
        // Checked again and held under the charge lock, so a cron charge of the agreement and this payment never both happen.
        $txnId = \ClientFence\Tools::withLock($this->di, 'cf:card-charge:' . (int) $invoice->id, function () use ($adapter, $invoice, $token): ?string {
            if ($this->di['dbal']->fetchOne('SELECT status FROM invoice WHERE id = ?', [(int) $invoice->id]) !== \Model_Invoice::STATUS_UNPAID
                || \ClientFence\Mod\Invoice\PendingPayments::forInvoice($this->di, (int) $invoice->id) !== null) {
                return null;
            }
            $txnId = $adapter->checkoutPaid($invoice, $token);
            // Taken: the cron never charges the agreement for it, also while PayPal holds the payment.
            \ClientFence\Mod\Invoice\SavedCards::hold($this->di, (int) $invoice->id, 'Payment ' . $txnId . ' is not completed yet.');

            return $txnId;
        });
        $this->di['cache']->deleteItem(self::paypalKey($token));
        if ($txnId === null) {
            return $this->movesOn('invoice/' . $invoice->hash);
        }
        $this->di['mod_service']('Invoice', 'Transaction')->createAndProcess([
            'invoice_id' => (int) $invoice->id,
            'gateway_id' => $adapter->gatewayId(),
            'source' => 'paypal_autopay_return',
            'get' => ['paypal_txn' => $txnId, 'invoice_id' => (int) $invoice->id],
        ]);

        return $this->movesOn('invoice/thank-you/' . $invoice->hash);
    }

    /** ClientFence core patch: hosted payments take only what the invoice page offers (Receipts::paymentMethods()): its site, product categories, currency and one-time payments. */
    private function offered(\Model_Invoice $invoice, int $gatewayId): bool
    {
        if (!\ClientFence\Site::shows($this->di, 'gateway', $gatewayId, \ClientFence\Site::forRecord($this->di, 'invoice', (int) $invoice->id))
            || $this->di['mod_service']('Invoice', 'PayGateway')->enabledFor($gatewayId, (string) $invoice->currency) === null) {
            return false;
        }
        $allowed = \ClientFence\Mod\Invoice\ServicePayGateway::invoiceCategoryGateways($this->di, $invoice);

        return $allowed === null || in_array($gatewayId, $allowed, true);
    }

    /** The gateway the payment page's link or the provider's return names (?gateway=), 0 for a link without one (CF-346). */
    private function chosenGateway(\ClientFence\App $app): int
    {
        return (int) $app->getRequest()->query->get('gateway', '');
    }

    /** The signed-in client's ID when the account owner (not an authorized user) is signed in. */
    private function ownerSignedIn(): int
    {
        $this->di['is_client_logged'];
        $user = \ClientFence\Mod\Client\Users::context($this->di);
        if ($user !== null && !$user['owner']) {
            throw new InformationException('Only the account owner can save a payment method.', null, 403);
        }

        return (int) $this->di['session']->get('client_id');
    }

    /** ClientFence: sends the client to PayPal to save their account. */
    public function get_paypal_save(\ClientFence\App $app): Response
    {
        $adapter = $this->paypalForClient();
        $setup = $adapter->vaultSetup((string) $this->di['url']->link('payment-methods/paypal/saved'), (string) $this->di['url']->link('payment-methods'));
        $this->paypalBind($setup['id'], ['client' => (int) $this->di['session']->get('client_id')]);

        return $app->redirectUrl($setup['url']);
    }

    /** ClientFence: back from PayPal: keeps the approved account for the client who started saving it, in this browser. */
    public function get_paypal_saved(\ClientFence\App $app): Response
    {
        $this->keepSessionCookie();
        $setupId = (string) $app->getRequest()->query->get('approval_token_id');
        $flow = $this->paypalFlow($setupId);
        $adapter = \ClientFence\Mod\Invoice\SavedCards::paypal($this->di);
        if ($flow === null || $adapter === null) {
            throw new InformationException('Your PayPal account was not saved. Please try again.');
        }
        $adapter->vaultSaved((int) $flow['client'], $setupId);
        $this->di['cache']->deleteItem(self::paypalKey($setupId));

        return $this->movesOn('payment-methods');
    }

    /** ClientFence: "Pay and save my PayPal account" on the client's own unpaid invoice. */
    public function get_invoice_paypal_save(\ClientFence\App $app, $hash): Response
    {
        $clientId = $this->ownerSignedIn();
        $invoice = $this->di['db']->findOne('Invoice', 'hash = ? AND client_id = ? AND approved = 1 AND status = ?', [(string) $hash, $clientId, \Model_Invoice::STATUS_UNPAID]);
        if (!$invoice instanceof \Model_Invoice || !\ClientFence\Site::recordInScope($this->di, 'invoice', (int) $invoice->id)) {
            return $app->redirect('invoice');
        }
        $adapter = \ClientFence\Mod\Invoice\SavedCards::paypal($this->di, \ClientFence\Site::forRecord($this->di, 'invoice', (int) $invoice->id)) ?? throw new InformationException('Saved PayPal accounts are not available.');
        // A payment still clearing: a new one would pay twice.
        if (\ClientFence\Mod\Invoice\PendingPayments::forInvoice($this->di, (int) $invoice->id) !== null) {
            return $app->redirect('invoice/' . $invoice->hash);
        }
        // ClientFence core patch: a method the invoice's site offers only (offered()).
        if (!$this->offered($invoice, $adapter->gatewayId())) {
            return $app->redirect('invoice/' . $invoice->hash);
        }
        // A stale payment page of this method: its fee comes back on the invoice before the payment is set up (GatewayFees.php).
        \ClientFence\Mod\Invoice\GatewayFees::apply($this->di, $invoice, $adapter->gatewayId());
        $order = $adapter->vaultOrder($invoice, (string) $this->di['url']->link('invoice/paypal-paid'), (string) $this->di['url']->link('invoice/' . $invoice->hash));
        $this->paypalBind($order['id'], ['invoice' => (int) $invoice->id, 'gateway' => $adapter->gatewayId()]);

        return $app->redirectUrl($order['url']);
    }

    /** ClientFence: back from PayPal: takes the payment of the approved order, records it and keeps the account. */
    public function get_invoice_paypal_paid(\ClientFence\App $app): Response
    {
        $this->keepSessionCookie();
        $orderId = (string) $app->getRequest()->query->get('token');
        $flow = $this->paypalFlow($orderId);
        if ($flow === null) {
            return $this->movesOn('invoice');
        }
        $invoice = $this->di['db']->getExistingModelById('Invoice', (int) $flow['invoice'], 'Invoice not found');
        $adapter = \ClientFence\Mod\Invoice\SavedCards::started($this->di, \Payment_Adapter_PayPalEmail::class, $invoice, (int) ($flow['gateway'] ?? 0));
        if ($adapter === null) {
            return $this->movesOn('invoice');
        }
        // Paid another way meanwhile: the approved order is left to expire, never taken as well.
        if ($invoice->status !== \Model_Invoice::STATUS_UNPAID) {
            $this->di['cache']->deleteItem(self::paypalKey($orderId));

            return $this->movesOn('invoice/' . $invoice->hash);
        }
        $captureId = $adapter->vaultCapture($invoice, $orderId);
        // Kept until PayPal took the payment, so that the client can come back again after an error.
        $this->di['cache']->deleteItem(self::paypalKey($orderId));
        // Taken: the cron never charges the saved account for it, also while PayPal holds the payment.
        \ClientFence\Mod\Invoice\SavedCards::hold($this->di, (int) $invoice->id, 'Payment ' . $captureId . ' is not completed yet.');
        $this->di['mod_service']('Invoice', 'Transaction')->createAndProcess([
            'invoice_id' => (int) $invoice->id,
            'gateway_id' => $adapter->gatewayId(),
            'source' => 'paypal_return',
            'get' => ['paypal_capture' => $captureId, 'invoice_id' => (int) $invoice->id],
        ]);

        return $this->movesOn('invoice/thank-you/' . $invoice->hash);
    }

    /*
     * The way back from PayPal comes without the SameSite=Strict session cookie (security mode "strict"), as with
     * Google sign-in (Client/Google.php). So PayPal's token is kept in the cache with the client or invoice and the
     * hash of a SameSite=Lax cookie that the browser does send then: only the browser that went to PayPal can finish.
     */
    private const PAYPAL_COOKIE = 'paypal_return';
    private const PAYPAL_SECONDS = 10800;

    private static function paypalKey(string $token): string
    {
        return 'clientfence_paypal_' . hash('sha256', $token);
    }

    private function paypalBind(string $token, array $flow): void
    {
        $bind = bin2hex(random_bytes(32));
        $item = $this->di['cache']->getItem(self::paypalKey($token));
        $item->set($flow + ['bind' => hash('sha256', $bind)]);
        $item->expiresAfter(self::PAYPAL_SECONDS);
        $this->di['cache']->save($item);
        $secure = (bool) \ClientFence\Config::getProperty('security.force_https', true) || $this->di['request']->isSecure();
        $this->di['cookie_queue']->queue(self::PAYPAL_COOKIE, $bind, time() + self::PAYPAL_SECONDS, '/', null, $secure, true, 'Lax');
    }

    /** The flow PayPal's token belongs to when this browser started it, or null. */
    private function paypalFlow(string $token): ?array
    {
        $cookie = (string) $this->di['request']->cookies->get(self::PAYPAL_COOKIE, '');
        $item = $this->di['cache']->getItem(self::paypalKey($token));
        $flow = $item->isHit() ? $item->get() : null;

        return $token !== '' && $cookie !== '' && is_array($flow) && hash_equals((string) $flow['bind'], hash('sha256', $cookie)) ? $flow : null;
    }

    /** Without the session cookie this request has a new, empty session: its cookie must not replace the client's. */
    private function keepSessionCookie(): void
    {
        if (!$this->di['request']->cookies->has(session_name())) {
            header_remove('Set-Cookie');
        }
    }

    /**
     * A page that moves on, not a redirect: a redirect would still come from PayPal and again miss the session cookie.
     * $notice shows on the next page as a warning (palisade.js flashMessage(), from sessionStorage).
     * ClientFence core patch (CF-893): ipn.php uses the same warning on return from a card payment.
     */
    public function movesOn(string $path, string $notice = ''): Response
    {
        $next = (string) $this->di['url']->link($path);
        $html = htmlspecialchars($next, ENT_QUOTES, 'UTF-8');
        $json = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES;
        $js = json_encode($next, $json);
        $flash = $notice === '' ? '' : 'try{sessionStorage.setItem("flash-message",' . json_encode($notice, $json) . ');sessionStorage.setItem("flash-message-type","warning");}catch(e){}';
        $continue = htmlspecialchars(__trans('Continue'), ENT_QUOTES, 'UTF-8');

        return new Response(
            "<!doctype html><html><head><meta charset=\"utf-8\"><meta name=\"referrer\" content=\"no-referrer\"><meta http-equiv=\"refresh\" content=\"0;url={$html}\"><title>{$continue}</title></head>"
            . "<body><p><a href=\"{$html}\">{$continue}</a></p><script nonce=\"" . \ClientFence\Csp::nonce() . "\">{$flash}location.replace({$js});</script></body></html>",
            200,
            ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex']
        );
    }

    /** The PayPal adapter for a signed-in account owner when clients can save PayPal accounts. */
    private function paypalForClient(): \Payment_Adapter_PayPalEmail
    {
        $this->di['is_client_logged'];
        $user = \ClientFence\Mod\Client\Users::context($this->di);
        if ($user !== null && !$user['owner']) {
            throw new InformationException('Only the account owner can save a payment method.', null, 403);
        }

        return \ClientFence\Mod\Invoice\SavedCards::paypal($this->di) ?? throw new InformationException('Saved PayPal accounts are not available.');
    }

    public function get_payment_methods(\ClientFence\App $app): string
    {
        $this->di['is_client_logged'];

        return $app->render('mod_invoice_payment_methods', ['cards' => $this->di['api_client']->invoice_card_list()]);
    }

    public function get_invoices(\ClientFence\App $app): string
    {
        $this->di['is_client_logged'];

        return $app->render('mod_invoice_index');
    }

    public function get_invoice(\ClientFence\App $app, $hash): string|Response
    {
        $data = [
            'hash' => $hash,
        ];
        $invoice = $this->getInvoiceOrRedirect($app, $data);
        if ($invoice instanceof Response) {
            return $invoice;
        }

        return $app->render('mod_invoice_invoice', ['invoice' => $invoice]);
    }

    public function get_invoice_print(\ClientFence\App $app, $hash): string|Response
    {
        $data = [
            'hash' => $hash,
        ];
        $invoice = $this->getInvoiceOrRedirect($app, $data);
        if ($invoice instanceof Response) {
            return $invoice;
        }

        return $app->render('mod_invoice_print', ['invoice' => $invoice]);
    }

    public function get_thankyoupage(\ClientFence\App $app, $hash): string|Response
    {
        $data = [
            'hash' => $hash,
        ];
        $invoice = $this->getInvoiceOrRedirect($app, $data);
        if ($invoice instanceof Response) {
            return $invoice;
        }

        return $app->render('mod_invoice_thankyou', ['invoice' => $invoice]);
    }

    public function get_banklink(\ClientFence\App $app, $hash, $id): string|Response
    {
        $data = [
            'allow_subscription' => $app->getRequest()->query->getBoolean('allow_subscription', true),
            'hash' => $hash,
            'gateway_id' => $id,
            'auto_redirect' => true,
        ];

        $api = $this->di['api_guest'];
        $invoice = $this->getInvoiceOrRedirect($app, $data);
        if ($invoice instanceof Response) {
            return $invoice;
        }

        try {
            $payment = $api->invoice_payment($data);
        } catch (\ClientFence\Exception $e) {
            if ($e instanceof InformationException && $this->isInvoiceAccessDenied($e)) {
                return $this->invoiceDenied($app);
            }
            // ClientFence core patch: a recurring-only gateway chosen at checkout for an invoice that cannot be a subscription: its page offers the methods that can pay it.
            // ClientFence core patch (CF-752): so for an unknown or switched-off method (813, 814) and an invoice not waiting for payment (815).
            if (in_array($e->getCode(), [813, 814, 815], true)) {
                return $app->redirect('invoice/' . $invoice['hash']);
            }

            throw $e;
        }
        // ClientFence core patch: read again after the payment set the gateway and its fee line, so the amount due shown is the one charged.
        $invoice = $this->getInvoiceOrRedirect($app, $data);
        if ($invoice instanceof Response) {
            return $invoice;
        }

        return $app->render('mod_invoice_banklink', ['payment' => $payment, 'invoice' => $invoice]);
    }

    public function get_pdf(\ClientFence\App $app, $hash): Response
    {
        $api = $this->di['api_guest'];
        $data = [
            'hash' => $hash,
        ];

        try {
            $response = $api->invoice_pdf($data);
        } catch (InformationException $e) {
            if ($this->isInvoiceAccessDenied($e)) {
                return $this->invoiceDenied($app);
            }

            throw $e;
        }

        if (!$response instanceof Response) {
            throw new \ClientFence\Exception('Invoice PDF response could not be generated');
        }

        return $response;
    }

    private function getInvoiceOrRedirect(\ClientFence\App $app, array $data): array|Response
    {
        $api = $this->di['api_guest'];

        try {
            return $api->invoice_get($data);
        } catch (InformationException $e) {
            if ($this->isInvoiceAccessDenied($e)) {
                return $this->invoiceDenied($app);
            }

            throw $e;
        }
    }

    private function isInvoiceAccessDenied(InformationException $e): bool
    {
        return (int) $e->getCode() === 403;
    }

    /**
     * ClientFence core patch: a signed-out visitor goes to the sign-in page and then back to this invoice
     * link (as ticket links do); a signed-in client goes to their invoice list.
     */
    private function invoiceDenied(\ClientFence\App $app): Response
    {
        $this->di['is_client_logged'];

        return $app->redirect('invoice');
    }

    /**
     * ClientFence: a payment receipt (Receipts.php). It opens for the client who sent it and for
     * staff with support permission (admin and client sign-ins share one session), so the ticket
     * never shows the admin area's address. Anyone else gets "not found", and a visitor who is not
     * signed in goes to the sign-in page.
     */
    public function get_receipt(\ClientFence\App $app, $id): Response
    {
        $auth = $this->di['auth'];
        $receipt = \ClientFence\Mod\Invoice\Receipts::find((string) $id);
        // ClientFence core patch: and on a site that keeps its records apart, receipts of that site's invoices only (ClientFence\Site::recordScope()).
        if ($auth->isClientLoggedIn() && $receipt !== null
            && (int) ($receipt['meta']['client_id'] ?? 0) === (int) $this->di['loggedin_client']->id
            && \ClientFence\Site::recordInScope($this->di, 'invoice', (int) ($receipt['meta']['invoice_id'] ?? 0), true)) {
            return \ClientFence\Mod\Invoice\Receipts::response($receipt);
        }
        if ($auth->isAdminLoggedIn()) {
            // ClientFence core patch: staff receipt downloads require permission to view their support tickets.
            $this->di['mod_service']('staff')->checkPermissionsAndThrowException('support', 'view');
            // ClientFence core patch: a receipt link in a ticket still requires access to the invoice's site.
            if ($receipt !== null && \ClientFence\Site::staffMayOpen($this->di, 'invoice', (int) $receipt['meta']['invoice_id'], 'view')) {
                return \ClientFence\Mod\Invoice\Receipts::response($receipt);
            }
        } else {
            // Not signed in: the sign-in page, then back here.
            $this->di['is_client_logged'];
        }

        return new Response('Receipt not found', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /**
     * ClientFence: the account statement page; dates that are not valid show their message and
     * the whole account is shown.
     */
    public function get_statement(\ClientFence\App $app): string
    {
        $this->di['is_client_logged'];
        $api = $this->di['api_client'];
        $dates = $this->statementDates();
        $error = null;
        try {
            $statement = $api->invoice_statement($dates);
        } catch (\ClientFence\InformationException $e) {
            $error = $e->getMessage();
            $dates = [];
            $statement = $api->invoice_statement([]);
        }

        return $app->render('mod_invoice_statement', ['statement' => $statement, 'error' => $error, 'dates' => $dates]);
    }

    /**
     * ClientFence: the client's quotes.
     */
    public function get_quotes(\ClientFence\App $app): string
    {
        $this->di['is_client_logged'];

        return $app->render('mod_invoice_quotes', ['quotes' => $this->di['api_client']->invoice_quote_get_list([])]);
    }

    /**
     * ClientFence: a quote by its link, for the client or prospect it is for (signed in or not):
     * view, accept or decline it, download the PDF.
     */
    public function get_quote(\ClientFence\App $app, $hash): string
    {
        return $app->render('mod_invoice_quote', ['quote' => $this->di['api_guest']->invoice_quote_get(['hash' => $hash])]);
    }

    public function get_quote_pdf(\ClientFence\App $app, $hash): Response
    {
        return $this->di['api_guest']->invoice_quote_pdf(['hash' => $hash]);
    }

    /**
     * ClientFence: the account statement as a PDF in the client's language.
     */
    public function get_statement_pdf(\ClientFence\App $app): \Symfony\Component\HttpFoundation\Response
    {
        $this->di['is_client_logged'];

        return $this->di['api_client']->invoice_statement_pdf($this->statementDates());
    }

    /** `from` and `to` in the query string (text values only). */
    private function statementDates(): array
    {
        $dates = [];
        $query = $this->di['request']->query->all();
        foreach (['from', 'to'] as $name) {
            if (isset($query[$name]) && is_string($query[$name]) && $query[$name] !== '') {
                $dates[$name] = mb_substr($query[$name], 0, 20);
            }
        }

        return $dates;
    }
}
