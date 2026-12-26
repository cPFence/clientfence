<?php

declare(strict_types=1);

namespace ClientFence\Mod\Support;

use ClientFence\Doctrine\RowLock;
use ClientFence\InformationException;
use ClientFence\Mod\Support\Entity\SupportTicket;
use ClientFence\Site;

final class TicketMove
{
    public static function move(\Pimple\Container $di, int $ticketId, int $clientId): void
    {
        $db = $di['em']->getConnection();
        $filesystem = $di['filesystem'];
        $moved = [];

        $db->beginTransaction();
        try {
            $lock = RowLock::suffix($db);
            $ticket = $db->fetchAssociative('SELECT client_id, author_name, author_email, rel_type, rel_id FROM support_ticket WHERE id = ?' . $lock, [$ticketId]);
            if ($ticket === false) {
                throw new InformationException('Ticket not found.');
            }
            $oldClientId = (int) $ticket['client_id'];
            if ($oldClientId === $clientId) {
                throw new InformationException('The ticket already belongs to this client.');
            }
            if (Site::ownKey($di, 'ticket', $ticketId) !== Site::ownKey($di, 'client', $clientId)) {
                throw new InformationException('The client is on a different site.');
            }

            $owner = ['client_id' => $clientId];
            $update = $owner + ['updated_at' => date('Y-m-d H:i:s')];
            if ($ticket['rel_type'] === SupportTicket::REL_TYPE_ORDER
                && $db->fetchOne('SELECT id FROM client_order WHERE id = ? AND client_id = ?', [$ticket['rel_id'], $clientId]) === false) {
                $update += ['rel_type' => null, 'rel_id' => null, 'rel_task' => null, 'rel_new_value' => null, 'rel_status' => null];
            }

            if ($oldClientId === 0) {
                $update['access_hash'] = null;
                $db->update(TicketMerge::TABLE, ['access_hash' => null], ['merged_into' => $ticketId]);
                // Keep the guest's name if a later merge deletes the original ticket row.
                $name = trim((string) $ticket['author_name']) ?: (string) $ticket['author_email'];
                $db->executeStatement(
                    'INSERT INTO support_ticket_author (message_id, ticket_id, client_id, user_id, name, created_at)
                     SELECT id, support_ticket_id, ?, 0, ?, ? FROM support_ticket_message
                     WHERE support_ticket_id = ? AND admin_id IS NULL AND (client_id IS NULL OR client_id = 0)',
                    [$clientId, mb_substr($name, 0, 201), $update['updated_at'], $ticketId],
                );
            } else {
                TicketSecrets::forgetTicket($db, $ticketId, true);
                $proxy = $db->fetchAssociative(
                    'SELECT u.id, c.first_name, c.last_name, COALESCE(c.email, u.email) AS email FROM client_user u
                     JOIN client_user_account a ON a.user_id = u.id AND a.client_id = ?
                     JOIN client c ON c.id = u.own_client_id WHERE c.id = ?',
                    [$clientId, $oldClientId],
                );
                if ($proxy !== false) {
                    $name = trim($proxy['first_name'] . ' ' . $proxy['last_name']) ?: $proxy['email'];
                    $db->executeStatement(
                        'INSERT INTO support_ticket_author (message_id, ticket_id, client_id, user_id, name, created_at)
                         SELECT m.id, m.support_ticket_id, ?, ?, ?, ? FROM support_ticket_message m
                         WHERE m.support_ticket_id = ? AND m.client_id = ? AND m.admin_id IS NULL
                           AND NOT EXISTS (SELECT 1 FROM support_ticket_author a WHERE a.message_id = m.id)',
                        [$clientId, $proxy['id'], mb_substr($name, 0, 201), $update['updated_at'], $ticketId, $oldClientId],
                    );
                }
            }
            $db->update('support_ticket', $update, ['id' => $ticketId]);
            $db->update('support_ticket_author', $owner, ['ticket_id' => $ticketId]);
            $db->executeStatement('DELETE FROM ' . TicketFeedback::REQUESTS . ' WHERE ticket_id = ? AND answered_at IS NULL', [$ticketId]);
            $files = $db->fetchAllAssociative('SELECT client_id, token FROM support_ticket_file WHERE ticket_id = ? AND removed_at IS NULL' . $lock, [$ticketId]);
            $db->update('support_ticket_file', $owner, ['ticket_id' => $ticketId]);
            foreach ($files as $file) {
                $from = TicketFiles::path((int) $file['client_id'], (string) $file['token']);
                $to = TicketFiles::path($clientId, (string) $file['token']);
                $filesystem->mkdir(dirname($to), 0700);
                $filesystem->rename($from, $to);
                $moved[] = [$from, $to];
            }
            if ($oldClientId === 0) {
                $guestEmail = strtolower(trim((string) $ticket['author_email']));
                $cc = TicketCc::list($di, $ticketId);
                if ($guestEmail !== '' && !in_array($guestEmail, $cc, true)) {
                    // Checked here: a refusal inside TicketCc::save() would mark this transaction rollback-only.
                    try {
                        $list = TicketCc::addresses($di, [...$cc, $guestEmail], (string) $db->fetchOne('SELECT email FROM client WHERE id = ?', [$clientId]));
                    } catch (InformationException) {
                        $list = null; // The client's own address, a staff address or a full list: nothing to add.
                    }
                    if ($list !== null) {
                        TicketCc::save($di, $ticketId, $list);
                    }
                }
            }
            $db->commit();
        } catch (\Throwable $e) {
            foreach ($moved as [$from, $to]) {
                try {
                    $filesystem->rename($to, $from);
                } catch (\Throwable) {
                }
            }
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }

            throw $e;
        }

        $di['logger']->info('Moved ticket #%s from client #%s to client #%s', $ticketId, $oldClientId, $clientId);
    }
}
