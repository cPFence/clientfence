<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

/**
 * Invoice processing.
 */

namespace ClientFence\Mod\Invoice\Api;

use ClientFence\Mod\Invoice\InvoiceOperation;
use ClientFence\Mod\Invoice\InvoicePayments;
use ClientFence\Site;
use ClientFence\Validation\Api\RequiredParams;

class Guest extends \ClientFence\Api\AbstractApi
{
    /**
     * Get invoice details.
     *
     * @return array
     *
     * @throws \ClientFence\Exception
     */
    #[RequiredParams(['hash' => 'Invoice hash was not passed'])]
    public function get($data)
    {
        if (!preg_match('/^[a-f0-9]{30,60}$/', (string) $data['hash'])) {
            // ClientFence core patch: 404 (was 4001, a server error on the invoice page) for a malformed link.
            throw new \ClientFence\InformationException('Invalid invoice hash', null, 404);
        }

        $this->limitUnlessOwner('invoice_get', (string) $data['hash']);

        $model = $this->getDi()['db']->findOne('Invoice', 'hash = :hash', ['hash' => $data['hash']]);
        if (!$model) {
            throw new \ClientFence\InformationException('Invoice was not found', null, 404);
        }
        $service = $this->getService();
        $service->checkInvoiceAuth($model, InvoiceOperation::READ);

        // ClientFence core patch (CF-759): how the invoice was paid, for its page; not in toApiArray(), which lists use too.
        return $service->toApiArray($model, true, $this->getIdentity()) + ['payments' => InvoicePayments::rows($this->getDi(), $model)];
    }

    /**
     * Get list of available payment gateways to pay for invoices.
     *
     * @optional string $format - if format is "pairs" then id=>name values are returned
     *
     * @return array
     */
    public function gateways($data)
    {
        $gatewayService = $this->getDi()['mod_service']('Invoice', 'PayGateway');

        if (isset($data['hash'])) {
            $invoice = $this->getDi()['db']->findOne('Invoice', 'hash = ?', [(string) $data['hash']]);
            if (!$invoice instanceof \Model_Invoice) {
                throw new \ClientFence\InformationException('Invoice not found', null, 812);
            }
            $this->getService()->checkInvoiceAuth($invoice, InvoiceOperation::READ);

            return $gatewayService->getActive($data, \ClientFence\Mod\Invoice\ServicePayGateway::invoiceCategoryGateways($this->getDi(), $invoice),
                Site::forRecord($this->getDi(), 'invoice', (int) $invoice->id));
        }

        return $gatewayService->getActive($data);
    }

    /**
     * Process invoice for selected gateway. Returned result can be processed
     * to redirect or to show required information. Returned result depends
     * on payment gateway.
     *
     * Tries to detect if invoice can be subscribed and if payment gateway supports subscriptions
     * uses subscription payment.
     *
     * @optional bool $auto_redirect - should payment adapter automatically redirect client or just print pay now button
     *
     * @return array
     *
     * @throws \ClientFence\Exception
     */
    public function payment($data)
    {
        if (empty($data['hash'])) {
            throw new \ClientFence\Exception('Invoice hash not passed. Missing param hash', null, 810);
        }

        if (!preg_match('/^[a-f0-9]{30,60}$/', (string) $data['hash'])) {
            throw new \ClientFence\Exception('Invalid invoice hash', null, 4001);
        }

        if (empty($data['gateway_id'])) {
            throw new \ClientFence\InformationException('Payment method not found. Missing param gateway_id', null, 811);
        }

        $this->limitUnlessOwner('invoice_payment', (string) $data['hash']);

        return $this->getService()->processInvoice($data);
    }

    /**
     * ClientFence core patch: the payment method picked on the invoice page becomes the invoice's, with its fee (GatewayFees::choose()).
     */
    #[RequiredParams(['hash' => 'Invoice hash was not passed', 'gateway_id' => 'Payment method not found. Missing param gateway_id'])]
    public function choose_gateway($data): bool
    {
        if (!preg_match('/^[a-f0-9]{30,60}$/', (string) $data['hash'])) {
            throw new \ClientFence\Exception('Invalid invoice hash', null, 4001);
        }
        $this->limitUnlessOwner('invoice_payment', (string) $data['hash']);
        $invoice = $this->getDi()['db']->findOne('Invoice', 'hash = ?', [(string) $data['hash']]);
        if (!$invoice instanceof \Model_Invoice) {
            throw new \ClientFence\InformationException('Invoice not found', null, 812);
        }
        $this->getService()->checkInvoiceAuth($invoice, InvoiceOperation::PAYMENT);
        \ClientFence\Mod\Invoice\GatewayFees::choose($this->getDi(), $invoice, (int) $data['gateway_id']);

        return true;
    }

    /**
     * ClientFence core patch (GitHub #41): a manual method's transfer details on the invoice link, without signing in, for
     * whoever may pay the invoice from it (as online gateways can). Empty for an invoice not waiting for payment or a
     * method that takes no transfers. The receipt upload still needs signing in (Api\Client::receipt_send()).
     */
    #[RequiredParams(['hash' => 'Invoice hash was not passed', 'gateway_id' => 'Payment method not found. Missing param gateway_id'])]
    public function payment_details($data): string
    {
        if (!preg_match('/^[a-f0-9]{30,60}$/', (string) $data['hash'])) {
            throw new \ClientFence\Exception('Invalid invoice hash', null, 4001);
        }
        $this->limitUnlessOwner('invoice_details', (string) $data['hash']);
        $di = $this->getDi();
        $invoice = $di['db']->findOne('Invoice', 'hash = ?', [(string) $data['hash']]);
        if (!$invoice instanceof \Model_Invoice) {
            throw new \ClientFence\InformationException('Invoice not found', null, 812);
        }
        $this->getService()->checkInvoiceAuth($invoice, InvoiceOperation::PAYMENT);
        try {
            // ClientFence core patch: only a method the invoice's site offers (ClientFence\Site::visible()).
            \ClientFence\Mod\Invoice\ServicePayGateway::assertInvoiceGateway($di, $invoice, (int) $data['gateway_id']);
            $gateway = \ClientFence\Mod\Invoice\Receipts::manualGateway($di, (int) $data['gateway_id'], $invoice);
        } catch (\ClientFence\InformationException) {
            return '';
        }
        if ($invoice->status !== \Model_Invoice::STATUS_UNPAID) {
            return '';
        }

        return (string) $di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($gateway)->getHtml($di['api_system'], (int) $invoice->id, false);
    }

    /**
     * Get whether the client add funds feature is enabled, or not.
     */
    public function funds_enabled(): bool
    {
        return $this->getService()->isFundsEnabled();
    }

    /**
     * Generates PDF for given invoice.
     *
     * @throws \ClientFence\Exception
     */
    #[RequiredParams(['hash' => 'Invoice hash was not passed'])]
    public function pdf($data)
    {
        if (!preg_match('/^[a-f0-9]{30,60}$/', (string) $data['hash'])) {
            // ClientFence core patch (CF-762): 404, as get() (was a server error on the PDF link).
            throw new \ClientFence\InformationException('Invalid invoice hash', null, 404);
        }

        $this->limitUnlessOwner('invoice_pdf', (string) $data['hash']);

        return $this->getService()->generatePDF($data['hash'], $this->getIdentity());
    }

    /**
     * ClientFence: payment methods for an amount, as the theme's payment cards show them (see
     * Receipts::paymentMethods()). With an unpaid invoice's `hash`, each method's total is that invoice's
     * balance with the method's gateway fee.
     */
    public function payment_methods($data): array
    {
        $amount = filter_var($data['amount'] ?? 0, FILTER_VALIDATE_FLOAT);
        $currency = strtoupper((string) ($data['currency'] ?? ''));
        if ($amount === false || $amount < 0 || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new \ClientFence\InformationException('Amount or currency is not valid.');
        }

        $invoice = isset($data['hash']) ? $this->getDi()['db']->findOne('Invoice', 'hash = ? AND status = ?', [(string) $data['hash'], \Model_Invoice::STATUS_UNPAID]) : null;

        // ClientFence: taxed: the taxed lines of an order before tax (the cart page), for the tax of a taxed fee.
        $taxed = filter_var($data['taxed'] ?? null, FILTER_VALIDATE_FLOAT);

        $allowed = null;
        if (!isset($data['hash']) && (!empty($data['cart']) || isset($data['taxed']))) {
            $cart = $this->getDi()['mod_service']('Cart');
            $allowed = $cart->cartCategoryGateways($cart->getSessionCart());
        } elseif (!isset($data['hash']) && !empty($data['product_id'])) {
            // ClientFence core patch: the one-page checkout offers only the methods its product's category allows.
            $allowed = \ClientFence\Mod\Invoice\ServicePayGateway::categoryGateways($this->getDi(), [(int) $data['product_id']]);
        }

        // ClientFence core patch: another site's invoice is not read on a site that keeps its records apart (ClientFence\Site::recordScope()).
        return \ClientFence\Mod\Invoice\Receipts::paymentMethods($this->getDi(), (float) $amount, $currency, (bool) ($data['subscribable'] ?? false), $invoice instanceof \Model_Invoice && strtoupper((string) $invoice->currency) === $currency && \ClientFence\Site::recordInScope($this->getDi(), 'invoice', (int) $invoice->id) ? $invoice : null, $taxed === false ? null : max(0.0, $taxed), $allowed);
    }

    /**
     * ClientFence: a quote by its link (Quotes.php), as its page shows it: no admin notes. `mine`:
     * the signed-in client is the one it is for; `invoice_url` then opens the invoice it made.
     */
    #[RequiredParams(['hash' => 'Quote hash was not passed'])]
    public function quote_get($data): array
    {
        $di = $this->getDi();
        $quote = $this->quoteByHash($data);
        $mine = $quote['client_id'] !== null && $quote['client_id'] === $this->signedInClient();
        $invoiceHash = $mine && $quote['invoice_id'] !== null ? $di['db']->getCell('SELECT hash FROM invoice WHERE id = :id', [':id' => $quote['invoice_id']]) : null;

        // The tax rule's name in the page language (forum #172).
        $quote['taxname'] = \ClientFence\Mod\Invoice\Quotes::taxName($di, $quote);

        // ClientFence core patch: the quote carries its site's Terms even when opened on another host.
        $termsUrl = Site::within($di, Site::forRecord($di, 'quote', $quote['id']), static fn (): string => ($di['mod_service']('system')->getCompany()['terms_url'] ?? '') ?: $di['url']->link('tos'));

        return \ClientFence\Mod\Invoice\Quotes::forViewer($quote) + [
            'mine' => $mine,
            'invoice_url' => $invoiceHash ? $di['url']->link('invoice/' . $invoiceHash) : null,
            'terms_url' => $termsUrl,
        ];
    }

    /**
     * ClientFence: accepts a quote on its page (Quotes::answer()): a prospect gets an account and
     * the invoice is made and emailed.
     */
    #[RequiredParams(['hash' => 'Quote hash was not passed'])]
    public function quote_accept($data): bool
    {
        $this->quoteAnswer($data, true);

        return true;
    }

    /** ClientFence: declines a quote on its page (Quotes::answer()): it becomes lost. */
    #[RequiredParams(['hash' => 'Quote hash was not passed'])]
    public function quote_decline($data): bool
    {
        $this->quoteAnswer($data, false);

        return true;
    }

    /** ClientFence: a quote as a PDF in the reader's language (QuotePdf.php). */
    #[RequiredParams(['hash' => 'Quote hash was not passed'])]
    public function quote_pdf($data): \Symfony\Component\HttpFoundation\Response
    {
        $this->getDi()['rate_limiter']->consumeOrThrow('quote_ip', (string) $this->getIp());

        return \ClientFence\Mod\Invoice\QuotePdf::response($this->getDi(), \ClientFence\Mod\Invoice\Quotes::forViewer($this->quoteByHash($data)), \Locale::getDefault());
    }

    private function quoteAnswer(array $data, bool $accept): void
    {
        $this->getDi()['rate_limiter']->consumeOrThrow('quote_ip', (string) $this->getIp());
        $quote = $this->quoteByHash($data);
        // ClientFence core patch: signed-in account users need quote access to answer their account's quotes.
        $context = \ClientFence\Mod\Client\Users::context($this->getDi());
        if ($context !== null && $quote['client_id'] === $context['client_id'] && !\ClientFence\Mod\Client\Users::allows($context, 'quotes')) {
            throw new \ClientFence\InformationException('You do not have permission to do this. Ask the account owner for access.', null, 403);
        }
        \ClientFence\Mod\Invoice\Quotes::answer($this->getDi(), (string) $data['hash'], $accept, $this->signedInClient(), (string) $this->getIp());
    }

    private function quoteByHash(array $data): array
    {
        \ClientFence\Mod\Invoice\Quotes::ensure($this->getDi());
        $quote = \ClientFence\Mod\Invoice\Quotes::findByHash($this->getDi(), (string) $data['hash']);
        // ClientFence core patch: a site that keeps its records apart opens its own quotes only (ClientFence\Site::recordScope()).
        if ($quote === null || !\ClientFence\Site::recordInScope($this->getDi(), 'quote', $quote['id'])) {
            throw new \ClientFence\InformationException('Quote not found', [], 404);
        }

        return $quote;
    }

    /** The client signed in to this session, if any (an authorized user acts for the account). */
    private function signedInClient(): ?int
    {
        $clientId = (int) ($this->getDi()['session']->get('client_id') ?? 0);

        return $clientId > 0 ? $clientId : null;
    }

    /**
     * ClientFence core patch: the limits slow the guessing of invoice links. The signed-in client's own invoices are
     * not limited (as in WHMCS): the client area opens them through these guest routes, and 10 views an hour per
     * address broke the invoice page for everyone behind that address.
     */
    private function limitUnlessOwner(string $limit, string $hash): void
    {
        $di = $this->getDi();
        if ($di['auth']->isClientLoggedIn() && (int) $di['dbal']->fetchOne('SELECT client_id FROM invoice WHERE hash = ?', [$hash]) === (int) $di['loggedin_client']->id) {
            return;
        }
        $di['rate_limiter']->consumeOrThrow($limit . '_ip', (string) $this->getIp());
        $di['rate_limiter']->consumeOrThrow($limit . '_hash', $hash);
    }
}
