<?php

declare(strict_types=1);

/**
 * ClientFence (CF-807): a payment notice that its gateway did not send is refused before ipn.php records it. An adapter with
 * noticeGenuine(array $ipn): ?bool says so: true, false (refused), or null when it cannot tell now (the client's return, a
 * notice that is read back from the provider, no answer): then it is recorded and processed as without the check. Staff learn
 * of refused notices, which a wrong secret causes too, from the bell and System Health until one is accepted.
 */

namespace ClientFence\Mod\Invoice;

use ClientFence\Mod\Clientfence\Notifications;

final class NoticeCheck
{
    /** The mod_clientfence_state rows, one per gateway: "accepted" or "refused", what the last checked notice was. */
    private const string STATE = 'payment_notices_';
    /** System Health stops warning when no notice was refused for this long (Stripe sends one again for 3 days). */
    private const int HEALTH_DAYS = 7;

    /** The provider's answer about a notice ipn.php just checked: [its body, true, false, null (not clear) or the error]. */
    private static ?array $answer = null;
    /** Whether the provider did not answer about the notice of this request: ipn.php then asks for it again (503). */
    public static bool $unanswered = false;
    /** Whether the gateway proved that it sent the notice of this request. */
    public static bool $genuine = false;

    /** Whether ipn.php refuses this notice: its gateway did not send it. */
    public static function refused(\Pimple\Container $di, int $gatewayId, object $adapter, array $ipn): bool
    {
        self::$unanswered = self::$genuine = false;
        if (!is_callable([$adapter, 'noticeGenuine'])) {
            return false;
        }
        try {
            $genuine = $adapter->noticeGenuine($ipn);
        } catch (\Throwable $e) {
            // Processing it meets the same error and keeps it on the transaction.
            $di['logger']->warning('Payment notice of gateway #%s could not be checked before it was recorded: %s', $gatewayId, $e->getMessage());

            return false;
        }
        self::$genuine = $genuine === true;
        // Someone who opens the callback address in a browser sent no notice.
        $empty = ($ipn['server']['REQUEST_METHOD'] ?? '') !== 'POST' && empty($ipn['post']) && ($ipn['http_raw_post_data'] ?? '') === '' && array_diff_key($ipn['get'] ?? [], ['gateway_id' => true]) === [];
        if ($genuine !== null && !$empty) {
            self::remember($di, $gatewayId, $genuine);
        }

        return $genuine === false;
    }

    /** Asks the provider about a notice before it is recorded; null: it did not answer ($check threw) or that is not clear. confirmed() uses this answer. */
    public static function ask(string $body, callable $check): ?bool
    {
        try {
            $answer = $check();
        } catch (\Throwable $e) {
            $answer = $e;
        }
        self::$answer = [$body, $answer];
        self::$unanswered = $answer instanceof \Throwable;

        return is_bool($answer) ? $answer : null;
    }

    /** While a notice is processed: the answer ask() got for it in this request, so the provider is asked once, or a new one. */
    public static function confirmed(string $body, callable $check): bool
    {
        [$asked, $answer] = self::$answer ?? [null, null];
        self::$answer = null;
        if ($asked !== $body) {
            $answer = $check();
        }
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer === true;
    }

    /** @return array<int, string> the names of the gateways whose last checked notice was refused, for System Health */
    public static function refusing(\Pimple\Container $di): array
    {
        $gateways = [];
        $db = $di['em']->getConnection();
        $since = date('Y-m-d H:i:s', strtotime('-' . self::HEALTH_DAYS . ' days'));
        foreach ($db->fetchAllAssociative('SELECT name FROM mod_clientfence_state WHERE name LIKE ? AND value = ? AND updated_at >= ?', [self::STATE . '%', 'refused', $since]) as $row) {
            $id = (int) substr((string) $row['name'], strlen(self::STATE));
            $gateway = $db->fetchOne('SELECT name FROM pay_gateway WHERE id = ?', [$id]);
            if ($gateway !== false) {
                $gateways[$id] = (string) $gateway;
            }
        }

        return $gateways;
    }

    private static function remember(\Pimple\Container $di, int $gatewayId, bool $genuine): void
    {
        $name = self::STATE . $gatewayId;
        $now = date('Y-m-d H:i:s');
        $db = $di['dbal'];
        try {
            $last = $db->fetchOne('SELECT value FROM mod_clientfence_state WHERE name = ?', [$name]);
            if (!$genuine || $last !== 'accepted') {
                $db->executeStatement('REPLACE INTO mod_clientfence_state (name, value, updated_at) VALUES (?, ?, ?)', [$name, $genuine ? 'accepted' : 'refused', $now]);
            }
            if (!$genuine) {
                $gateway = (string) $db->fetchOne('SELECT name FROM pay_gateway WHERE id = ?', [$gatewayId]);
                Notifications::staff($di, 'notice_refused', ['gateway' => $gateway], 'invoice/gateway/' . $gatewayId, 'invoice', null, 'notice_refused:' . $gatewayId . ':' . date('YmdH'));
            } elseif ($last === 'refused') {
                // The secret is right: the refused ones were not the provider's, or it was corrected since.
                $db->executeStatement('UPDATE ' . Notifications::TABLE . ' SET read_at = ? WHERE dedupe LIKE ? AND read_at IS NULL', [$now, 'notice_refused:' . $gatewayId . ':%']);
            }
        } catch (\Throwable $e) {
            // Never in the way of a payment.
            $di['logger']->warning('The check of a payment notice of gateway #%s was not noted: %s', $gatewayId, $e->getMessage());
        }
    }
}
