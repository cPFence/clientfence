<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Invoice;

use ClientFence\Environment;
use ClientFence\InjectionAwareInterface;
use ClientFence\Tools;

class ServiceTransaction implements InjectionAwareInterface
{
    // ClientFence core patch (0.8.9 port): callback input must be bounded before unauthenticated allocation.
    public const int MAX_CALLBACK_BODY_SIZE = 1048576;
    // ClientFence core patch (CF-939): of a notice its gateway did not prove, as anyone can send one.
    public const int MAX_UNPROVEN_SIZE = 65536;

    // ClientFence core patch (CF-291): public, so a gateway's duplicate check lets a claim this old be taken again too.
    public const int PROCESSING_RECOVERY_TIMEOUT = 300;

    // ClientFence core patch (CF-821): a declined payment reaches us twice, with the client's return and with the gateway's own
    // notice, and each leaves a row. Each return hides one notice of the same payment and reason (the text may be translated, the
    // gateway's status is not), so a second try is still listed; an earlier notice without a reason only waited. A return has a
    // source of its own, or came to ipn.php with "redirect" (ServicePayGateway::getCallbackRedirect()).
    private const string FAILED_AGAIN = <<<'SQL'
        (COALESCE(m.status, '') = 'error' AND COALESCE(m.ipn, '') LIKE '{"source":"ipn"%' AND m.ipn NOT LIKE '%"redirect":%'
            AND COALESCE((SELECT SUM(CASE WHEN t.ipn LIKE '{"source":"ipn"%' AND t.ipn NOT LIKE '%"redirect":%' THEN (CASE WHEN t.id = m.id OR (t.id < m.id AND COALESCE(t.error, '') <> '') THEN -1 ELSE 0 END)
                WHEN t.ipn LIKE '{"source":%' THEN 1 ELSE 0 END) FROM `transaction` t
                WHERE t.invoice_id = m.invoice_id AND t.gateway_id = m.gateway_id AND t.txn_id = m.txn_id AND t.status = 'error'
                AND (COALESCE(t.error, '') = COALESCE(m.error, '') OR (t.type = m.type AND t.txn_status = m.txn_status))), -1) >= 0)
        SQL;

    protected ?\Pimple\Container $di = null;
    private ?bool $transactionIpnHashColumnExists = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function processReceivedATransactions(): bool
    {
        $this->di['logger']->info('Executed action to process received transactions');
        $received = $this->getReceived();
        foreach ($received as $transaction) {
            $txId = $transaction['id'] ?? null;
            $model = $this->di['db']->getExistingModelById('Transaction', $txId);
            $this->preProcessTransaction($model);
        }

        return true;
    }

    public function update(\Model_Transaction $model, array $data): bool
    {
        $this->di['events_manager']->fire(['event' => 'onBeforeAdminTransactionUpdate', 'params' => ['id' => $model->id]]);

        // ClientFence core patch (CF-414): the edit form sends an empty invoice for a payment without one (imported from WHMCS).
        $model->invoice_id = ($data['invoice_id'] ?? null) === '' ? null : ($data['invoice_id'] ?? $model->invoice_id);
        $model->txn_id = $data['txn_id'] ?? $model->txn_id;
        $model->txn_status = $data['txn_status'] ?? $model->txn_status;
        $model->gateway_id = $data['gateway_id'] ?? $model->gateway_id;
        $model->amount = $data['amount'] ?? $model->amount;
        $model->currency = $data['currency'] ?? $model->currency;
        $model->type = $data['type'] ?? $model->type;
        $model->note = $data['note'] ?? $model->note;
        $model->status = $data['status'] ?? $model->status;
        $model->error = $data['error'] ?? $model->error;
        $model->error_code = $data['error_code'] ?? $model->error_code;
        $model->validate_ipn = $data['validate_ipn'] ?? $model->validate_ipn;
        $model->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($model);
        $this->di['events_manager']->fire(['event' => 'onAfterAdminTransactionUpdate', 'params' => ['id' => $model->id]]);

        $this->di['logger']->info('Updated transaction #%s', $model->id);

        return true;
    }

    public function createAndProcess($ipn)
    {
        $id = $this->create($ipn);

        $tx = $this->di['db']->getExistingModelById('Transaction', $id);
        if ($tx->status === \Model_Transaction::STATUS_PROCESSED && empty($tx->error)) {
            return $id;
        }

        try {
            $this->processTransaction($id);
        } catch (\Throwable $e) {
            $this->markTransactionError($id, $e);

            throw $e;
        }

        return $id;
    }

    /**
     * Process a transaction by ID, catching and logging any errors.
     *
     * Used for asynchronous webhook processing where the HTTP response has
     * already been sent (e.g. via fastcgi_finish_request). Ensures errors
     * are recorded on the transaction without propagating to the caller.
     */
    public function processAndCatchErrors(int $id): void
    {
        $tx = $this->di['db']->getExistingModelById('Transaction', $id);
        if ($tx->status === \Model_Transaction::STATUS_PROCESSED && empty($tx->error)) {
            return;
        }

        try {
            $this->processTransaction($id);
        } catch (\Throwable $e) {
            $this->markTransactionError($id, $e);
        }
    }

    public function create(array $data)
    {
        $this->di['events_manager']->fire(['event' => 'onBeforeAdminTransactionCreate', 'params' => $data]);

        $skip_validation = Tools::normalizeBoolean($data['skip_validation'] ?? false);
        if (!empty($data['gateway_id'])) {
            try {
                $this->di['db']->getExistingModelById('PayGateway', $data['gateway_id'], 'Gateway was not found');
            } catch (\Exception) {
                if (isset($this->di['logger'])) {
                    $this->di['logger']->warning('IPN with invalid gateway_id rejected: ' . $data['gateway_id']);
                }

                throw new \ClientFence\InformationException('Invalid payment gateway');
            }
        }
        if (!$skip_validation) {
            if (!isset($data['invoice_id'])) {
                throw new \ClientFence\InformationException('Transaction invoice ID is missing');
            }

            if (!isset($data['gateway_id'])) {
                throw new \ClientFence\InformationException('Payment gateway ID is missing');
            }
            $this->di['db']->getExistingModelById('Invoice', $data['invoice_id'], 'Invoice was not found');
            $this->di['db']->getExistingModelById('PayGateway', $data['gateway_id'], 'Gateway was not found');
        }

        // Early duplicate check: if gateway + external transaction identifier already exists
        // and is processed, return the existing transaction id to ensure idempotency.
        $txnIdCandidate = $data['txn_id']
            ?? ($data['post']['txn_id'] ?? null)
            ?? ($data['get']['txn_id'] ?? null)
            ?? ($data['post']['payment_intent'] ?? null)
            ?? ($data['get']['payment_intent'] ?? null);
        // ClientFence core patch (CF-291): only an empty reference is no reference; a "0" one skipped this check.
        if (is_scalar($txnIdCandidate) && (string) $txnIdCandidate !== '' && !empty($data['gateway_id'])) {
            $existing = $this->di['db']->findOne('Transaction', 'txn_id = ? AND gateway_id = ?', [$txnIdCandidate, $data['gateway_id']]);
            if ($existing instanceof \Model_Transaction && $existing->status == \Model_Transaction::STATUS_PROCESSED) {
                $this->di['logger']->info('Duplicate transaction ignored, returning existing processed transaction #%s', $existing->id);

                return $existing->id;
            }
        }

        $ipn = [
            'source' => is_string($data['source'] ?? null) ? $data['source'] : null,
            'get' => (isset($data['get']) && is_array($data['get'])) ? $data['get'] : null,
            'post' => (isset($data['post']) && is_array($data['post'])) ? $data['post'] : null,
            'http_raw_post_data' => $data['http_raw_post_data'] ?? null,
            'server' => $data['server'] ?? null,
        ];

        // Fallback dedupe: compute a canonical hash of the IPN payload and
        // look up an existing transaction by (gateway_id, ipn_hash).
        $ipn_hash = $this->ipnHash($ipn);
        $supportsIpnHash = $this->supportsTransactionIpnHash();
        // ClientFence core patch: a transaction staff create has no notice data, so all of them on one
        // payment method had the same hash and the second one returned the first (already paid)
        // transaction. Only real gateway notices are deduplicated by hash.
        $hasNotice = !empty($ipn['get']) || !empty($ipn['post']) || !empty($ipn['http_raw_post_data']);
        // ClientFence core patch (CF-177): Mark as Paid's record carries post[invoice_id], so marking a reversed invoice paid again
        // found the reversed record and could never be recorded. Staff records are never deduplicated by hash.
        if ($hasNotice && ($ipn['source'] ?? null) !== 'admin' && $supportsIpnHash && !empty($data['gateway_id']) && !empty($ipn_hash)) {
            $existingByHash = $this->di['db']->findOne('Transaction', 'gateway_id = ? AND ipn_hash = ?', [$data['gateway_id'], $ipn_hash]);
            if ($existingByHash instanceof \Model_Transaction) {
                $this->di['logger']->info('Duplicate transaction detected by IPN hash, returning existing transaction #%s', $existingByHash->id);

                return $existingByHash->id;
            }
        }

        $transaction = $this->di['db']->dispense('Transaction');
        $transaction->gateway_id = $data['gateway_id'] ?? null;
        $transaction->invoice_id = $data['invoice_id'] ?? null;
        $transaction->txn_id = $data['txn_id'] ?? null;
        if ($supportsIpnHash) {
            $transaction->ipn_hash = $ipn_hash ?? null;
        }
        $transaction->status = 'received';
        $transaction->ip = $this->di['request']->getClientIp();
        // ClientFence core patch: a notice keeps its headers and basic request fields, not the server's environment values
        // (Activity/ApiLog.php); the hash above still covers the whole request, so duplicates are found as before.
        $ipn['server'] = \ClientFence\Mod\Activity\ApiLog::noticeServer($ipn['server']);
        $transaction->ipn = json_encode($ipn);
        $transaction->note = $data['note'] ?? null;
        // ClientFence core patch: the amount and currency of a staff-created transaction were dropped,
        // so processing it credited the invoice total whatever was received.
        if (($ipn['source'] ?? null) === 'admin') {
            if (isset($data['amount']) && is_numeric($data['amount']) && (float) $data['amount'] > 0) {
                $transaction->amount = round((float) $data['amount'], 2);
            }
            if (isset($data['currency']) && is_string($data['currency']) && trim($data['currency']) !== '') {
                $transaction->currency = strtoupper(trim($data['currency']));
            }
        }
        $transaction->created_at = date('Y-m-d H:i:s');
        $transaction->updated_at = date('Y-m-d H:i:s');
        $newId = $this->di['db']->store($transaction);

        $this->di['logger']->info('Received transaction %s from payment gateway %s', $newId, $transaction->gateway_id);

        $this->di['events_manager']->fire(['event' => 'onAfterAdminTransactionCreate', 'params' => ['id' => $newId]]);

        return $newId;
    }

    private function supportsTransactionIpnHash(): bool
    {
        if ($this->transactionIpnHashColumnExists !== null) {
            return $this->transactionIpnHashColumnExists;
        }

        try {
            $schemaManager = $this->di['dbal']->createSchemaManager();
            $columns = array_map(static fn ($column) => $column->getName(), $schemaManager->listTableColumns('transaction'));
            $indexes = array_map(static fn ($index) => $index->getName(), $schemaManager->listTableIndexes('transaction'));

            $supported = in_array('ipn_hash', $columns, true) && in_array('transaction_ipn_hash_idx', $indexes, true);
        } catch (\Throwable $e) {
            if (isset($this->di['logger'])) {
                $this->di['logger']->warning('Could not determine whether transaction.ipn_hash exists; disabling IPN hash dedupe: %s', $e->getMessage());
            }

            return false;
        }

        $this->transactionIpnHashColumnExists = $supported;

        return $this->transactionIpnHashColumnExists;
    }

    public function delete(\Model_Transaction $model): bool
    {
        $id = $model->id;
        $this->di['db']->trash($model);
        $this->di['logger']->info('Removed transaction #%s', $id);

        return true;
    }

    public function toApiArray(\Model_Transaction $model, $deep = false, $identity = null): array
    {
        $gateway = null;
        if ($model->gateway_id) {
            $gtw = $this->di['db']->load('PayGateway', $model->gateway_id);
            if ($gtw instanceof \Model_PayGateway) {
                $gateway = $gtw->name;
            }
        }

        $result = [
            'id' => $model->id,
            'invoice_id' => $model->invoice_id,
            'txn_id' => $model->txn_id,
            'txn_status' => $model->txn_status,
            'gateway_id' => $model->gateway_id,
            'gateway' => $gateway,
            'amount' => (float) ($model->amount ?? 0),
            'currency' => $model->currency,
            'type' => $model->type,
            'status' => $model->status,
            'ip' => $model->ip,
            'validate_ipn' => $model->validate_ipn,
            'error' => $model->error,
            'error_code' => $model->error_code,
            'note' => $model->note,
            'created_at' => $model->created_at,
            'updated_at' => $model->updated_at,
        ];
        if ($deep) {
            $result['ipn'] = json_decode($model->ipn ?? '', true) ?? [];
        }

        return $result;
    }

    /**
     * Convert a transaction search result without loading its model and gateway again.
     */
    public function searchResultToApiArray(array $row): array
    {
        return [
            'id' => $row['id'],
            'invoice_id' => $row['invoice_id'],
            'txn_id' => $row['txn_id'],
            'txn_status' => $row['txn_status'],
            'gateway_id' => $row['gateway_id'],
            'gateway' => $row['gateway'] ?? null,
            'amount' => (float) ($row['amount'] ?? 0),
            'currency' => $row['currency'],
            'type' => $row['type'],
            'status' => $row['status'],
            'ip' => $row['ip'],
            'validate_ipn' => $row['validate_ipn'],
            'error' => $row['error'],
            'error_code' => $row['error_code'],
            'note' => $row['note'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
            // ClientFence core patch (CF-414): a payment without an invoice names its client (one moved onto an invoice keeps an old client_id).
            'client_id' => $row['invoice_id'] === null ? ($row['client_id'] ?? null) : null,
            'client_name' => $row['invoice_id'] === null ? (trim(($row['client_first_name'] ?? '') . ' ' . ($row['client_last_name'] ?? '')) ?: null) : null,
        ];
    }

    /** ClientFence core patch (CF-414): staff see the payments of their sites' invoices, one without an invoice by its client's site (ClientFence\Site::staffSql()); `m` the transaction, `i` its invoice. */
    private function staffSiteSql(): ?string
    {
        $site = \ClientFence\Site::staffSql($this->di, 'invoice', 'i');

        return $site === null ? null : "((m.invoice_id IS NOT NULL AND {$site})"
            . ' OR (m.invoice_id IS NULL AND EXISTS (SELECT 1 FROM client cf_c WHERE cf_c.id = m.client_id AND ' . \ClientFence\Site::staffSql($this->di, 'client', 'cf_c') . ')))';
    }

    public function getSearchQuery(array $data, bool $clientArea = false): array
    {
        // ClientFence core patch (CF-414): the client of a payment without an invoice (transaction.client_id), for the staff list.
        $sql = 'SELECT m.*, pg.name AS gateway, c.first_name AS client_first_name, c.last_name AS client_last_name
                FROM transaction as m
                LEFT JOIN invoice as i on m.invoice_id = i.id
                LEFT JOIN pay_gateway as pg on m.gateway_id = pg.id
                LEFT JOIN client as c on c.id = m.client_id
                WHERE 1 ';

        $id = $data['id'] ?? null;
        $search = $data['search'] ?? null;
        $invoice_hash = $data['invoice_hash'] ?? null;
        $invoice_id = $data['invoice_id'] ?? null;
        $gateway_id = $data['gateway_id'] ?? null;
        $client_id = $data['client_id'] ?? null;
        $status = $data['status'] ?? null;
        $currency = $data['currency'] ?? null;
        $type = $data['type'] ?? null;
        $txn_id = $data['txn_id'] ?? null;

        $date_from = $data['date_from'] ?? null;
        $date_to = $data['date_to'] ?? null;

        $params = [];
        if ($id) {
            $sql .= ' AND m.id = :id';
            $params['id'] = $id;
        } else {
            $sql .= ' AND NOT ' . self::FAILED_AGAIN;
        }

        if ($status) {
            $sql .= ' AND m.status = :status';
            $params['status'] = $status;
        }

        if ($invoice_hash) {
            $sql .= ' AND i.hash = :hash';
            $params['hash'] = $invoice_hash;
        }

        if ($invoice_id) {
            $sql .= ' AND m.invoice_id = :invoice_id';
            $params['invoice_id'] = $invoice_id;
        }

        if ($gateway_id) {
            $sql .= ' AND m.gateway_id = :gateway_id';
            $params['gateway_id'] = $gateway_id;
        }

        if ($client_id) {
            // ClientFence core patch (CF-414): staff also see the client's payments without an invoice; the client area does not.
            $sql .= $clientArea ? ' AND i.client_id = :client_id' : ' AND (m.invoice_id IN (SELECT id FROM invoice WHERE client_id = :client_id) OR (m.invoice_id IS NULL AND m.client_id = :tx_client_id))';
            $params['client_id'] = $client_id;
            if (!$clientArea) {
                $params['tx_client_id'] = $client_id;
            }
        }

        // ClientFence core patch: the client area of a site that keeps its records apart lists the payments of that site's invoices only (ClientFence\Site::recordScope()).
        if ($clientArea && ($scope = \ClientFence\Site::scopeSql($this->di, 'i.site', 'i.client_id', 'site_scope')) !== null) {
            $sql .= ' AND ' . $scope[0];
            $params += $scope[1];
        }
        // ClientFence core patch: staff see the payments of the invoices of their sites only (ClientFence\Site::staffSql()).
        if (!$clientArea && ($site = $this->staffSiteSql()) !== null) {
            $sql .= ' AND ' . $site;
        }

        if ($currency) {
            $sql .= ' AND m.currency = :currency';
            $params['currency'] = $currency;
        }

        if ($type) {
            $sql .= ' AND m.type = :type';
            $params['type'] = $type;
        }

        if ($txn_id) {
            $sql .= ' AND m.txn_id = :txn_id';
            $params['txn_id'] = $txn_id;
        }

        if ($date_from) {
            $sql .= ' AND UNIX_TIMESTAMP(m.created_at) >= :date_from';
            // ClientFence core patch: an unreadable date is refused with a message (with strict types date() got false and threw a TypeError).
            $params['date_from'] = (strtotime((string) $date_from) ?: throw new \ClientFence\InformationException('Enter a valid date.'));
        }

        if ($date_to) {
            $sql .= ' AND UNIX_TIMESTAMP(m.created_at) <= :date_to';
            // ClientFence core patch: the to date includes that whole day (it was compared with midnight at its start).
            $params['date_to'] = strtotime('tomorrow', (strtotime((string) $date_to) ?: throw new \ClientFence\InformationException('Enter a valid date.'))) - 1;
        }

        if ($search) {
            $sql .= ' AND (m.note LIKE :note OR m.invoice_id LIKE :search_invoice_id OR m.txn_id LIKE :search_txn_id OR m.ipn LIKE :ipn)';
            $params['note'] = "%$search%";
            $params['search_invoice_id'] = "%$search%";
            $params['search_txn_id'] = "%$search%";
            $params['ipn'] = "%$search%";
        }

        $sql .= ' ORDER BY m.id DESC';

        return [$sql, $params];
    }

    /**
     * Processed transactions of a client's invoices per currency, as the reports count them: a refund
     * or a negative amount is out (positive), everything else is in. The type may be empty.
     *
     * @return list<array{currency: string, in: float, out: float, balance: float}>
     */
    public function getClientTotals(int $clientId): array
    {
        // ClientFence core patch: the client page shows total in, total out and balance per currency.
        // ClientFence core patch: of the invoices of the staff member's sites only (ClientFence\Site::staffSql()).
        $sql = "SELECT COALESCE(NULLIF(m.currency, ''), i.currency) AS cur,
                    SUM(CASE WHEN m.type = 'refund' OR m.amount < 0 THEN 0 ELSE m.amount END) AS total_in,
                    SUM(CASE WHEN m.type = 'refund' OR m.amount < 0 THEN ABS(m.amount) ELSE 0 END) AS total_out
                FROM transaction as m
                LEFT JOIN invoice as i on m.invoice_id = i.id
                WHERE (m.invoice_id IN (SELECT id FROM invoice WHERE client_id = ?) OR (m.invoice_id IS NULL AND m.client_id = ?)) AND m.status = ?" . (($site = $this->staffSiteSql()) === null ? '' : ' AND ' . $site) . '
                GROUP BY cur
                ORDER BY cur';
        // ClientFence core patch (CF-414): with the client's payments without an invoice (transaction.client_id), as the list shows them.
        $rows = $this->di['db']->getAll($sql, [$clientId, $clientId, \Model_Transaction::STATUS_PROCESSED]);

        return array_map(static fn (array $row): array => [
            'currency' => (string) $row['cur'],
            'in' => round((float) $row['total_in'], 2),
            'out' => round((float) $row['total_out'], 2),
            'balance' => round((float) $row['total_in'] - (float) $row['total_out'], 2),
        ], $rows);
    }

    public function counter(): array
    {
        // ClientFence core patch: the counts keep to the payments of the staff member's sites' invoices (ClientFence\Site::staffSql()).
        $site = $this->staffSiteSql();
        $sql = 'SELECT m.status, count(m.id) as counter
            FROM transaction m' . ($site === null ? ' WHERE ' : ' LEFT JOIN invoice i ON i.id = m.invoice_id WHERE ' . $site . ' AND ') . 'NOT ' . self::FAILED_AGAIN . '
            GROUP BY m.status';
        $rows = $this->di['db']->getAll($sql);
        $data = [];
        foreach ($rows as $row) {
            $data[$row['status']] = $row['counter'];
        }

        return [
            'total' => array_sum($data),
            \Model_Transaction::STATUS_RECEIVED => $data[\Model_Transaction::STATUS_RECEIVED] ?? 0,
            \Model_Transaction::STATUS_APPROVED => $data[\Model_Transaction::STATUS_APPROVED] ?? 0,
            \Model_Transaction::STATUS_PROCESSING => $data[\Model_Transaction::STATUS_PROCESSING] ?? 0,
            \Model_Transaction::STATUS_PROCESSED => $data[\Model_Transaction::STATUS_PROCESSED] ?? 0,
            \Model_Transaction::STATUS_ERROR => $data[\Model_Transaction::STATUS_ERROR] ?? 0,
        ];
    }

    public function getStatusPairs(): array
    {
        // ClientFence core patch: translated labels, as in the other status lists.
        return [
            \Model_Transaction::STATUS_RECEIVED => __trans('Received'),
            \Model_Transaction::STATUS_APPROVED => __trans('Approved'),
            \Model_Transaction::STATUS_PROCESSING => __trans('Processing'),
            \Model_Transaction::STATUS_PROCESSED => __trans('Processed'),
            \Model_Transaction::STATUS_ERROR => __trans('Error'),
            // ClientFence core patch (CF-144): staff payments undone with Reverse payment.
            \Model_Transaction::STATUS_REVERSED => __trans('Reversed'),
        ];
    }

    public function getStatuses(): array
    {
        return [
            \Model_Transaction::STATUS_RECEIVED => 'Received',
            \Model_Transaction::STATUS_APPROVED => 'Approved/Verified',
            \Model_Transaction::STATUS_PROCESSING => 'Processing',
            \Model_Transaction::STATUS_PROCESSED => 'Processed',
            \Model_Transaction::STATUS_ERROR => 'Error',
            \Model_Transaction::STATUS_REVERSED => 'Reversed',
        ];
    }

    public function getGatewayStatuses(): array
    {
        return [
            \Payment_Transaction::STATUS_SUCCEEDED => __trans('Succeeded'),
            \Payment_Transaction::STATUS_COMPLETE => __trans('Complete'),
            \Payment_Transaction::STATUS_PENDING => __trans('Pending validation'),
            \Payment_Transaction::STATUS_FAILED => __trans('Failed'),
            \Payment_Transaction::STATUS_UNKNOWN => __trans('Unknown'),
        ];
    }

    public function getTypes(): array
    {
        return [
            \Payment_Transaction::TXTYPE_PAYMENT => __trans('Payment'),
            \Payment_Transaction::TXTYPE_REFUND => __trans('Refund'),
            \Payment_Transaction::TXTYPE_SUBSCR_CREATE => __trans('Subscription create'),
            \Payment_Transaction::TXTYPE_SUBSCR_CANCEL => __trans('Subscription cancel'),
            \Payment_Transaction::TXTYPE_UNKNOWN => __trans('Unknown'),
        ];
    }

    public function getReceived()
    {
        $sql = 'SELECT m.*
                FROM transaction as m
                WHERE m.status = :received_status
                    OR (m.status = :processing_status AND (m.updated_at IS NULL OR m.updated_at <= :processing_retry_after))
                ORDER BY m.id DESC';

        return $this->di['db']->getAll($sql, [
            'received_status' => \Model_Transaction::STATUS_RECEIVED,
            'processing_status' => \Model_Transaction::STATUS_PROCESSING,
            'processing_retry_after' => $this->getProcessingRecoveryThreshold(),
        ]);
    }

    private function getProcessingRecoveryThreshold(): string
    {
        return date('Y-m-d H:i:s', time() - self::PROCESSING_RECOVERY_TIMEOUT);
    }

    /**
     * Atomically claim a transaction for processing.
     * Uses conditional UPDATE to prevent race conditions when multiple
     * workers attempt to process the same transaction simultaneously.
     *
     * Accepts 'received' status immediately, allows stale 'processing'
     * transactions to be reclaimed after the recovery timeout, and allows
     * 'error' transactions to be retried (e.g. via the admin Process button
     * or PayPal IPN retries).
     *
     * @param int $id Transaction ID
     *
     * @return bool True if the transaction was successfully claimed, false if already being processed
     */
    public function claimForProcessing(int $id): bool
    {
        $affectedRows = $this->di['db']->exec(
            'UPDATE transaction SET status = ?, updated_at = ? WHERE id = ? AND (status IN (?, ?) OR (status = ? AND (updated_at IS NULL OR updated_at <= ?)))',
            [
                \Model_Transaction::STATUS_PROCESSING,
                date('Y-m-d H:i:s'),
                $id,
                \Model_Transaction::STATUS_RECEIVED,
                \Model_Transaction::STATUS_ERROR,
                \Model_Transaction::STATUS_PROCESSING,
                $this->getProcessingRecoveryThreshold(),
            ]
        );

        return $affectedRows > 0;
    }

    public function preProcessTransaction(\Model_Transaction $model): bool
    {
        // ClientFence core patch (CF-144): a reversed payment stays a record of the mistake: "Process" credited money that never
        // came (checked before the try: an error status would make it processable).
        if ($model->status === \Model_Transaction::STATUS_REVERSED) {
            throw new \ClientFence\InformationException('This payment was reversed and is kept as a record only. Record a new payment instead.');
        }
        try {
            // Processing failures throw, so reaching the return below means
            // the transaction was handled successfully regardless of what
            // the gateway adapter itself returns (some return void).
            $this->processTransaction($model->id);
        } catch (\Throwable $e) {
            $this->markTransactionError((int) $model->id, $e);

            throw $e;
        }

        $this->di['events_manager']->fire(['event' => 'onAfterAdminTransactionProcess', 'params' => ['id' => $model->id]]);
        $this->di['logger']->info('Processed transaction #%s', $model->id);

        return true;
    }

    /**
     * Mark a transaction as errored due to a processing failure.
     *
     * Reloads the transaction from the database so the status is current, and
     * only marks it as errored if it has not already been processed, ensuring
     * a successful processing is never clobbered by a stale exception.
     */
    private function markTransactionError(int $id, \Throwable $e): void
    {
        $tx = $this->di['db']->load('Transaction', $id);
        if (!$tx instanceof \Model_Transaction || $tx->status === \Model_Transaction::STATUS_PROCESSED) {
            return;
        }

        $tx->status = \Model_Transaction::STATUS_ERROR;
        $tx->error = $e->getMessage();
        $tx->error_code = $e->getCode();
        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);

        $this->di['logger']->error('Failed to process transaction #%s: %s', $id, $e->getMessage());
        // ClientFence core patch: staff who see invoices get a bell notification of a failed payment, one per gateway an
        // hour (each unsigned ipn.php request made an error transaction and a notice for every staff member).
        \ClientFence\Mod\Clientfence\Notifications::staff($this->di, 'payment_failed', ['id' => $id], 'invoice/transactions', 'invoice', null, 'payment_failed:' . (int) $tx->gateway_id . ':' . date('YmdH'));
    }

    /**
     * New simplified transaction processing logic.
     *
     * @since 2.9.11
     *
     * @param int $id
     *
     * @throws \ClientFence\Exception
     */
    public function processTransaction($id)
    {
        // ClientFence core patch: one run per transaction at a time. "Process" sent twice credited a bank
        // transfer twice; under the lock the adapter sees the first run's "processed" status.
        return Tools::withLock($this->di, 'fb:transaction:' . (int) $id, fn () => $this->processTransactionLocked($id));
    }

    private function processTransactionLocked($id)
    {
        /** @var \Model_Transaction|null $tx */
        $tx = $this->di['db']->load('Transaction', $id);
        if (!$tx) {
            throw new \ClientFence\Exception('Transaction :id not found.', ['id' => $id], 404);
        }

        if (empty($tx->gateway_id)) {
            throw new \ClientFence\Exception('Could not determine transaction origin. Transaction payment gateway is unknown.', null, 701);
        }

        $gtw = $this->di['db']->load('PayGateway', $tx->gateway_id);
        if (!$gtw instanceof \Model_PayGateway) {
            throw new \ClientFence\Exception('Cannot handle transaction received from unknown payment gateway: :id', [':id' => $tx->gateway_id], 704);
        }

        $payGatewayService = $this->di['mod_service']('Invoice', 'PayGateway');
        $adapter = $payGatewayService->getPaymentAdapter($gtw);
        if (!method_exists($adapter, 'processTransaction')) {
            throw new \ClientFence\Exception('Payment adapter :adapter does not support action :action', [':adapter' => $gtw->name, ':action' => 'processTransaction'], 705);
        }

        $ipn = json_decode($tx->ipn ?? '', true);
        if (!is_array($ipn)) {
            $ipn = [];
        }

        // ClientFence core patch (CF-683): "Process Again" on a recorded payment never asks the gateway again: once refunded there, its new status turned the paid row into an error.
        $recorded = $tx->status === \Model_Transaction::STATUS_PROCESSED && $tx->txn_status === 'Completed' && empty($tx->error);
        $result = $recorded ? null : $adapter->processTransaction($this->di['api_system'], (int) $id, $ipn, (int) $tx->gateway_id);
        // ClientFence core patch (CF-171): a part-paid invoice gets the fee on what is left, as after credit (GatewayFees.php); not while a payment is clearing.
        $invoice = $tx->invoice_id ? $this->di['db']->load('Invoice', (int) $tx->invoice_id) : null;
        if ($invoice instanceof \Model_Invoice && $invoice->gateway_id && PendingPayments::forInvoice($this->di, (int) $invoice->id) === null
            && !$this->paidNothing((int) $id)) {
            try {
                // ClientFence core patch: the processed payment may now pay the invoice with its fee (an old debt kept the adapter from it); the fee changes only if not.
                if (!$this->di['mod_service']('Invoice')->tryPayWithCredits($invoice)) {
                    GatewayFees::apply($this->di, $invoice, (int) $invoice->gateway_id);
                    // Without the fee, what was paid may now cover the invoice: settle it as the adapter tried to.
                    $this->di['mod_service']('Invoice')->tryPayWithCredits($this->di['db']->load('Invoice', (int) $invoice->id));
                }
            } catch (\Throwable $e) {
                $this->di['logger']->error('Invoice #%s: payment fee not updated after transaction #%s: %s', $invoice->id, $id, $e->getMessage());
            }
        }

        return $result;
    }

    /**
     * ClientFence core patch (CF-939, CF-987): a checkout nobody has paid settles nothing: open, still pending, declined or given up (no amount).
     * Unless its payment was recorded on another row: the adapter closes this one, and what it paid may still settle the invoice.
     */
    private function paidNothing(int $id): bool
    {
        return (bool) $this->di['dbal']->fetchOne(
            "SELECT 1 FROM `transaction` t WHERE t.id = ? AND (t.txn_status = 'unpaid'
                OR ((t.status IN (?, ?) OR (t.status = ? AND t.amount IS NULL)) AND COALESCE(t.txn_status, '') <> 'Completed' AND NOT EXISTS (
                    SELECT 1 FROM `transaction` paid WHERE paid.invoice_id = t.invoice_id AND paid.gateway_id = t.gateway_id
                        AND paid.txn_id = t.txn_id AND paid.status = ? AND paid.txn_status = 'Completed')))",
            [$id, \Model_Transaction::STATUS_RECEIVED, \Model_Transaction::STATUS_ERROR, \Model_Transaction::STATUS_PROCESSED, \Model_Transaction::STATUS_PROCESSED],
        );
    }

    public function process(\Model_Transaction $tx): \Model_Transaction
    {
        $transaction = $this->di['db']->load('Transaction', $tx->id);

        if ($this->_isProcessed($transaction)) {
            return $transaction;
        }

        try {
            $this->_parseIpnAndApprove($transaction);

            match ($transaction->type) {
                \Payment_Transaction::TXTYPE_PAYMENT => $this->_debit($transaction),
                \Payment_Transaction::TXTYPE_REFUND => $this->_refund($transaction),
                \Payment_Transaction::TXTYPE_SUBSCR_CREATE => $this->_subscribe($transaction),
                \Payment_Transaction::TXTYPE_SUBSCR_CANCEL => $this->_unsubscribe($transaction),
                default => throw new \ClientFence\Exception('Unknown transaction #:id type: :type', [':id' => $transaction->id, ':type' => $transaction->type], 632),
            };
        } catch (\Exception $e) {
            $transaction->status = \Model_Transaction::STATUS_ERROR;
            $transaction->error = $e->getMessage();
            $transaction->error_code = $e->getCode();
            $transaction->updated_at = date('Y-m-d H:i:s');
            $this->di['db']->store($transaction);
            // ClientFence core patch: a bell notification of this failed payment too, one per gateway an hour.
            \ClientFence\Mod\Clientfence\Notifications::staff($this->di, 'payment_failed', ['id' => (int) $transaction->id], 'invoice/transactions', 'invoice', null, 'payment_failed:' . (int) $transaction->gateway_id . ':' . date('YmdH'));

            if (defined('DEBUG')) {
                error_log($e->getMessage());
            }
            if (Environment::isTesting()) {
                throw $e;
            }
        }

        return $transaction;
    }

    private function _isProcessed(\Model_Transaction $tx): bool
    {
        if ($tx->status == \Model_Transaction::STATUS_PROCESSED) {
            $tx->error = null;
            $tx->error_code = null;
            $tx->updated_at = date('Y-m-d H:i:s');
            $this->di['db']->store($tx);

            return true;
        }

        if ($this->hasProcessedTransaction($tx)) {
            $tx->note .= 'Transaction was marked as processed. Transaction with same ID is already processed';
            $tx->updated_at = date('Y-m-d H:i:s');
            $this->di['db']->store($tx);

            $this->_markAsProcessed($tx);

            return true;
        }

        return false;
    }

    /**
     * Recursively sort array keys to produce a deterministic representation.
     */
    private function recursiveKsort($arr)
    {
        if (!is_array($arr)) {
            return $arr;
        }

        foreach ($arr as $k => $v) {
            if (is_array($v)) {
                $arr[$k] = $this->recursiveKsort($v);
            }
        }

        ksort($arr);

        return $arr;
    }

    /**
     * Normalize IPN payload into canonical JSON string.
     */
    private function normalizeIpn($ipn)
    {
        if (!is_array($ipn)) {
            return '';
        }

        $sorted = $this->recursiveKsort($ipn);

        return json_encode($sorted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Compute SHA-256 hash of normalized IPN payload.
     */
    private function ipnHash($ipn): ?string
    {
        $norm = $this->normalizeIpn($ipn);
        if (empty($norm)) {
            return null;
        }

        return hash('sha256', (string) $norm);
    }

    private function hasProcessedTransaction(\Model_Transaction $tx)
    {
        if (!$tx->txn_id) {
            return false;
        }

        $res = $this->di['db']->findOne('Transaction', 'status = "processed" and txn_id = ?', [$tx->txn_id]);

        // Return true when a processed transaction with the same txn_id exists.
        return !empty($res);
    }

    private function _markAsProcessed(\Model_Transaction $tx): void
    {
        $tx->error = null;
        $tx->error_code = null;
        $tx->status = \Model_Transaction::STATUS_PROCESSED;
        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);
    }

    private function _parseIpnAndApprove(\Model_Transaction &$tx): \Model_Transaction
    {
        if ($tx->status == \Model_Transaction::STATUS_APPROVED) {
            return $tx;
        }

        $invoiceService = $this->di['mod_service']('Invoice');
        $payGatewayService = $this->di['mod_service']('Invoice', 'PayGateway');

        $ipn = json_decode($tx->ipn ?? '', true) ?? [];

        if (empty($tx->gateway_id)) {
            throw new \ClientFence\Exception('Could not determine transaction origin. Transaction payment gateway is unknown.', null, 701);
        }

        $gtw = $this->di['db']->load('PayGateway', $tx->gateway_id);
        if (!$gtw instanceof \Model_PayGateway) {
            throw new \ClientFence\Exception('Cannot handle transaction received from unknown payment gateway: :id', [':id' => $tx->gateway_id], 704);
        }

        $adapter = $payGatewayService->getPaymentAdapter($gtw);
        if (!$tx->invoice_id && method_exists($adapter, 'getInvoiceId')) {
            $tx->invoice_id = $adapter->getInvoiceId($ipn);
        }

        if (!$tx->invoice_id) {
            throw new \ClientFence\Exception('Transaction :id is not associated with an invoice.', [':id' => $tx->id], 702);
        }

        $invoice = $this->di['db']->load('Invoice', $tx->invoice_id);
        if (!$invoice instanceof \Model_Invoice) {
            throw new \ClientFence\Exception('Invoice #:id not found', [':id' => $tx->invoice_id], 703);
        }

        $adapter = $payGatewayService->getPaymentAdapter($gtw, $invoice);
        $mpi = $invoiceService->getPaymentInvoice($invoice);

        if (!Environment::isTesting() && $tx->validate_ipn) {
            if (!$adapter->isIpnValid($ipn, $mpi)) {
                $tx->output = $adapter->getOutput();

                throw new \ClientFence\Exception('Instant payment notification (IPN) did not pass gateway :id validation', [':id' => $gtw->gateway], 706);
            }
            $tx->output = $adapter->getOutput();
        }

        if (!method_exists($adapter, 'getTransaction')) {
            throw new \ClientFence\Exception('Payment adapter :adapter does not support action :action', [':adapter' => $gtw->name, ':action' => 'getTransaction'], 705);
        }

        $response = $adapter->getTransaction($ipn, $mpi);
        if (!$response instanceof \Payment_Transaction) {
            throw new \ClientFence\Exception('Payment gateway :id method getTransaction should return Payment_Transaction object', [':id' => $gtw->gateway], 705);
        }

        // if tx type is already defined, do not set them again
        if ($response->getType()) {
            $tx->type = $response->getType();
        }

        if ($response->getId()) {
            $tx->txn_id = $response->getId();
        }

        if ($response->getStatus()) {
            $tx->txn_status = $response->getStatus();
        }

        if ($response->getSubscriptionId()) {
            $tx->s_id = $response->getSubscriptionId();
        }

        if ($response->getAmount()) {
            $tx->amount = $response->getAmount();
        }

        if ($response->getCurrency()) {
            $tx->currency = $response->getCurrency();
        }

        $tx->status = \Model_Transaction::STATUS_APPROVED;
        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);

        return $tx;
    }

    private function _debit(\Model_Transaction $tx)
    {
        if ($this->_isProcessed($tx)) {
            return $tx;
        }

        $this->_validateApprovedTransaction($tx);

        $this->debitTransaction($tx);

        $this->_markAsProcessed($tx);

        if ($tx->invoice_id) {
            try {
                $invoiceService = $this->di['mod_service']('Invoice');
                $invoiceService->tryPayWithCredits($tx->Invoice);
            } catch (\Exception $e) {
                if (defined('DEBUG')) {
                    error_log($e->getMessage());
                }
            }
        }
    }

    private function _refund(\Model_Transaction $tx): \Model_Transaction
    {
        if ($this->_isProcessed($tx)) {
            return $tx;
        }

        $this->_validateApprovedTransaction($tx);

        $invoice = $this->di['db']->load('Invoice', $tx->invoice_id);
        $note = sprintf('Transaction %s refund', $tx->id);

        $invoiceService = $this->di['mod_service']('Invoice');
        $invoiceService->refundInvoice($invoice, $note);

        $this->_markAsProcessed($tx);

        return $tx;
    }

    private function _subscribe(\Model_Transaction $tx): \Model_Transaction
    {
        if ($this->_isProcessed($tx)) {
            return $tx;
        }

        $this->_validateApprovedTransaction($tx);

        if (empty($tx->s_id)) {
            throw new \ClientFence\Exception('Cannot create subscription. Subscription ID from payment gateway was not received');
        }

        $invoice = $this->di['db']->load('Invoice', $tx->invoice_id);
        $subscriptionService = $this->di['mod_service']('Invoice', 'Subscription');
        $period = $subscriptionService->getSubscriptionPeriod($invoice);

        $s = $this->di['db']->dispense('Subscription');
        $s->client_id = $invoice->client_id;
        $s->pay_gateway_id = $tx->gateway_id;
        $s->sid = $tx->s_id;
        $s->period = $period;
        $s->rel_type = 'invoice';
        $s->rel_id = $invoice->id;
        $s->amount = $tx->amount;
        $s->currency = $invoice->currency;
        $s->status = 'active';
        $s->created_at = date('Y-m-d H:i:s');
        $s->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($s);

        $this->_markAsProcessed($tx);

        return $tx;
    }

    private function _unsubscribe(\Model_Transaction $tx): \Model_Transaction
    {
        if ($this->_isProcessed($tx)) {
            return $tx;
        }

        $serviceSubscription = $this->di['mod_service']('Subscription');
        $model = $this->di['db']->load('Subscription', $tx->s_id);
        if (!$model instanceof \Model_Subscription) {
            throw new \ClientFence\Exception('Subscription #:id was not found. Could not unsubscribe', [':id' => $tx->s_id]);
        }

        $serviceSubscription->unsubscribe($model);

        $this->_markAsProcessed($tx);

        return $tx;
    }

    private function _validateApprovedTransaction(\Model_Transaction $tx): void
    {
        if ($tx->status != \Model_Transaction::STATUS_APPROVED) {
            throw new \ClientFence\Exception('Only approved transaction can be processed');
        }

        if (empty($tx->invoice_id)) {
            throw new \ClientFence\Exception('Transaction :id is not associated with an invoice.', [':id' => $tx->id], 7022);
        }

        $invoice = $this->di['db']->load('Invoice', $tx->invoice_id);

        // check that payment currency is correct
        if ($invoice->currency != $tx->currency) {
            throw new \ClientFence\Exception('Transaction currency :code does not match required currency :required', [':code' => $tx->currency, ':required' => $invoice->currency], 709);
        }

        // check that payment status is completed if
        if ($tx->txn_status == \Payment_Transaction::STATUS_PENDING) {
            throw new \ClientFence\Exception('Transaction status on payment gateway is Pending. Only Complete or Unknown transactions can be processed.', null, 712);
        }
    }

    public function debitTransaction(\Model_Transaction $tx): void
    {
        $proforma = $this->di['db']->load('Invoice', $tx->invoice_id);
        $client = $this->di['db']->load('Client', $proforma->client_id);

        if ($client->currency != $proforma->currency) {
            throw new \ClientFence\Exception('Client currency does not match invoice currency');
        }

        // do not debit negative or zero amount
        if ($tx->amount < 0) {
            throw new \ClientFence\Exception('Cannot add negative amount to client balance for debit transaction');
        }

        $credit = $this->di['db']->dispense('ClientBalance');
        $credit->client_id = $client->id;
        $credit->type = 'transaction';
        $credit->rel_id = $tx->id;
        $credit->description = 'Invoice #' . $proforma->id . ' payment received from transaction #' . $tx->id;
        $credit->amount = $tx->amount;
        $credit->created_at = date('Y-m-d H:i:s');
        $credit->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($credit);
    }
}
