<?php

declare(strict_types=1);

/**
 * ClientFence: what a hosting panel's server manager offers the ClientFence pages (Panels::PANELS
 * lists the built-in panels and the features each one has). Implemented by the server managers ClientFence
 * ships, such as Server_Manager_Enhance.
 */

namespace ClientFence\Mod\Servicehosting\Panel;

interface PanelManager
{
    /**
     * The panel's plans (Plans::list() matches them to hosting plans).
     *
     * @return list<array<string, mixed>>
     */
    public function listPackages(): array;

    /**
     * What the account uses (feature "usage").
     */
    public function clientfenceUsage(\Server_Account $account): array;

    /**
     * The server the account's website runs on (feature "server").
     *
     * @return array{hostname: string, ip: ?string}
     */
    public function clientfenceServer(\Server_Account $account): array;

    /**
     * The domains of the client's websites on the account, its own first (the Email and DNS tabs' picker).
     *
     * @return list<string>
     */
    public function clientfenceWebsites(\Server_Account $account): array;

    /**
     * The email accounts of one of the account's websites, '' = its own (feature "email").
     */
    public function clientfenceMailboxes(\Server_Account $account, string $website = ''): Mailboxes;

    /**
     * One website's domains ('' = the account's own) and the addresses its DNS should point to (feature "dns"). A mail
     * server also lists the `records` its domain needs: Dns::records() looks them up and the page shows them to copy.
     * A manager with clientfenceRecordsFound(\Server_Account) is told when every required one is right.
     *
     * @return array{domains: list<array{domain: string, kind: string}>, web_ips: list<string>, mail_ips: list<string>, mail_host: string, records?: list<array{type: 'MX'|'TXT'|'CNAME', name: string, value: string, priority: ?int, purpose: 'mx'|'spf'|'dkim'|'dmarc'|'autoconfig'|'verify', required: bool, match: string}>}
     */
    public function clientfenceDomains(\Server_Account $account, string $website = ''): array;

    public function clientfenceBackups(\Server_Account $account): array;

    /** @return array{domain: string, startedAt: string} */
    public function clientfenceRestore(\Server_Account $account, string $websiteId, int $backupId, bool $includeEmails): array;
}
