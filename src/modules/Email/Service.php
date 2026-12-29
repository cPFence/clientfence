<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Email;

use ClientFence\Mod\Client\Entity\Client;
use ClientFence\Mod\Currency\Entity\Currency;
use ClientFence\Mod\Email\Entity\ActivityClientEmail;
use ClientFence\Mod\Email\Entity\EmailTemplate;
use ClientFence\Mod\Email\Entity\EmailTemplateGroup;
use ClientFence\Mod\Email\Entity\QueuedEmail;
use ClientFence\Mod\Email\Repository\ActivityClientEmailRepository;
use ClientFence\Mod\Email\Repository\EmailTemplateGroupRepository;
use ClientFence\Mod\Email\Repository\EmailTemplateRepository;
use ClientFence\Mod\Email\Repository\QueuedEmailRepository;
use ClientFence\Mod\Staff\Entity\Admin;
use ClientFence\Mod\Support\MailImport;
use ClientFence\Config;
use ClientFence\Environment;
use ClientFence\PaginationOptions;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;

class Service implements \ClientFence\InjectionAwareInterface
{
    /** ClientFence: emails carrying a sign-in, password or email confirmation link. */
    // ClientFence core patch: the welcome email after sign-up carries no link or code, so it is logged like WHMCS's (GitHub #100).
    public const SIGN_IN_LINK_TEMPLATES = [
        'mod_client_password_reset_request', 'mod_client_signup_admin', 'mod_client_confirm',
        'mod_client_user_password_reset', 'mod_staff_password_reset_request', 'mod_client_user_invite',
        'mod_client_clientfence_signin_pin', 'mod_staff_clientfence_signin_pin',
    ];

    /** ClientFence: staff templates sent to a plain address (a help desk's email, the test email to the signed-in staff member). */
    private const STAFF_TEMPLATES = ['mod_support_helpdesk_ticket_open', 'mod_email_test'];

    protected ?\Pimple\Container $di = null;
    protected EmailTemplateRepository $templateRepository;
    protected EmailTemplateGroupRepository $templateGroupRepository;
    protected ActivityClientEmailRepository $activityClientEmailRepository;
    protected QueuedEmailRepository $queuedEmailRepository;
    private Filesystem $filesystem;

    /** @var int[] */
    private static array $queuedAfterResponse = [];

    /**
     * Cache of the parsed "Bcc" setting for the lifetime of this instance, so an invalid
     * configured address is logged once per batch run rather than once per queued email.
     *
     * @var array<string, list<string>>
     */
    private array $validatedBccAddresses = [];

    public function __construct()
    {
        $this->filesystem = new Filesystem();
    }

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
        $this->templateRepository = $di['em']->getRepository(EmailTemplate::class);
        $this->templateGroupRepository = $di['em']->getRepository(EmailTemplateGroup::class);
        $this->activityClientEmailRepository = $di['em']->getRepository(ActivityClientEmail::class);
        $this->queuedEmailRepository = $di['em']->getRepository(QueuedEmail::class);
        if (isset($di['filesystem'])) {
            $this->filesystem = $di['filesystem'];
        }
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getTemplateRepository(): EmailTemplateRepository
    {
        return $this->templateRepository;
    }

    public function getTemplateGroupRepository(): EmailTemplateGroupRepository
    {
        return $this->templateGroupRepository;
    }

    public function getActivityClientEmailRepository(): ActivityClientEmailRepository
    {
        return $this->activityClientEmailRepository;
    }

    public function getQueuedEmailRepository(): QueuedEmailRepository
    {
        return $this->queuedEmailRepository;
    }

    public function getModulePermissions(): array
    {
        return [
            'view_email_history' => [
                'type' => 'bool',
                'display_name' => __trans('View email history'),
                'description' => __trans('Allows the staff member to view sent emails and queued email messages.'),
            ],
            'delete_email_history' => [
                'type' => 'bool',
                'display_name' => __trans('Delete email history'),
                'description' => __trans('Allows the staff member to delete sent email log entries.'),
            ],
            'send_emails' => [
                'type' => 'bool',
                'display_name' => __trans('Send emails'),
                'description' => __trans('Allows the staff member to send, resend, and process queued emails.'),
            ],
            'view_templates' => [
                'type' => 'bool',
                'display_name' => __trans('View email templates'),
                'description' => __trans('Allows the staff member to view email templates and template details.'),
            ],
            'manage_templates' => [
                'type' => 'bool',
                'display_name' => __trans('Manage email templates'),
                'description' => __trans('Allows the staff member to create, update, delete, reset, and regenerate email templates.'),
            ],
            'manage_settings' => [],
        ];
    }

    public function rmByClient(\Model_Client $client): bool
    {
        $this->getActivityClientEmailRepository()->deleteByClientId((int) $client->id);

        return true;
    }

    /**
     * ClientFence core patch: the subject and body of a template for $vars, neither queued nor sent
     * nor logged (sign-in PINs are emailed at once, outside the email log: Clientfence/SignInSecurity.php).
     * The template keeps $previewVars as its preview variables, never $vars.
     *
     * @return array{0: string, 1: string}
     */
    public function renderTemplate(string $code, array $vars, array $previewVars = [], ?string $timezone = null, ?string $locale = null): array
    {
        $template = $this->getOrCreateTemplateByCode($code, ['code' => $code]);
        if ($this->getVars($template) === []) {
            $this->setVars($template, $previewVars);
        }
        $render = fn (): array => $this->_parse($template, $vars, $timezone, $locale);

        // ClientFence core patch: a staff email (the staff sign-in PIN) on the primary site, as sendTemplate().
        return self::isStaffTemplate($code) ? \ClientFence\Site::within($this->di, \ClientFence\Site::primary(), $render) : $render();
    }

    /** ClientFence: a staff template (mod_staff_*, or one sent to a plain address: STAFF_TEMPLATES). */
    private static function isStaffTemplate(string $code): bool
    {
        return str_starts_with($code, 'mod_staff_') || in_array($code, self::STAFF_TEMPLATES, true);
    }

    /**
     * ClientFence core patch: the language an email goes out in, the recipient's if it is turned on, else the default.
     */
    public function recipientLocale(?string $lang): string
    {
        return in_array($lang, \ClientFence\i18n::getLocales(), true) ? $lang : (string) Config::getProperty('i18n.locale', 'en_US');
    }

    public function setVars(EmailTemplate $template, array $vars): bool
    {
        $encoded = json_encode($vars);
        if ($encoded === false) {
            throw new \ClientFence\Exception('Failed to encode email template variables.');
        }
        $template->setVars($this->di['crypt']->encrypt($encoded, Config::getProperty('info.salt')));
        $this->di['em']->flush();

        return true;
    }

    public function getVars(EmailTemplate $template): array
    {
        $vars = [];
        if ($template->getVars() !== null && $template->getVars() !== '') {
            $json = $this->di['crypt']->decrypt($template->getVars(), Config::getProperty('info.salt'));
            $decoded = is_string($json) ? json_decode($json, true) : null;
            $vars = is_array($decoded) ? $decoded : [];
        }

        // Invoice templates must remain previewable before an invoice email has
        // populated the stored example variables.
        if (str_starts_with($template->getActionCode(), 'mod_invoice_')) {
            $invoice = is_array($vars['invoice'] ?? null) ? $vars['invoice'] : [];
            $invoice['total'] ??= 0;
            if (empty($invoice['currency'])) {
                $currency = $this->di['mod_service']('currency')->getCurrencyRepository()->findDefault();
                if ($currency instanceof Currency) {
                    $invoice['currency'] = $currency->getCode();
                }
            }
            $vars['invoice'] = $invoice;
        }

        $defaults = $this->getTemplateVarDefaults($template->getActionCode(), $this->isCustomTemplate($template));
        if ($defaults !== []) {
            $vars = array_replace_recursive($defaults, $vars);
        }

        return $vars;
    }

    private function getTemplateVarDefaults(string $actionCode, bool $custom = false): array
    {
        $staff = [
            'id' => 1,
            'email' => 'staff@example.com',
            'name' => 'Staff Member',
            'signature' => '',
        ];
        $client = [
            'id' => 1,
            'email' => 'client@example.com',
            'email_approved' => true,
            'type' => 'individual',
            'company' => '',
            'company_vat' => '',
            'company_number' => '',
            'first_name' => 'Example',
            'last_name' => 'Client',
            'gender' => '',
            'birthday' => '',
            'phone_cc' => '',
            'phone' => '',
            'address_1' => '',
            'address_2' => '',
            'city' => '',
            'state' => '',
            'postcode' => '',
            'country' => '',
            'currency' => '',
            'lang' => '',
            'timezone' => '',
        ];
        $message = [
            'id' => 1,
            'content' => 'Example ticket message',
            'attachment' => '',
            'created_at' => '',
            'updated_at' => '',
            'author' => [
                'name' => 'Example Client',
                'role' => 'client',
            ],
        ];
        $ticket = [
            'id' => 1,
            'subject' => 'Example support ticket',
            'status' => 'open',
            'priority' => 100,
            'created_at' => '',
            'updated_at' => '',
            'replies' => 0,
            'first' => $message,
            'helpdesk' => [
                'id' => 1,
                'name' => 'Support',
                'can_reopen' => true,
            ],
            'author' => [
                'id' => 1,
                'name' => 'Example Client',
                'first_name' => 'Example',
                'last_name' => 'Client',
                'email' => 'client@example.com',
                'role' => 'client',
            ],
            'client' => [
                'id' => 1,
                'first_name' => 'Example',
                'last_name' => 'Client',
            ],
            'messages' => [$message],
        ];
        $staffTicket = $ticket;
        $staffTicket['client'] = $client;

        // ClientFence core patch: a custom template is checked with what sendTemplate() gives every email (the client
        // `c`, the `staff` member), as built-in ones are with theirs; "c" no longer "does not exist" before a first send.
        if ($custom) {
            return ['c' => $client, 'staff' => $staff];
        }

        return match ($actionCode) {
            'mod_support_ticket_staff_open',
            'mod_support_ticket_staff_close',
            'mod_support_ticket_staff_reply' => ['c' => $client, 'ticket' => $ticket],
            'mod_staff_ticket_open',
            'mod_staff_ticket_reply',
            'mod_staff_ticket_close' => ['staff' => $staff, 'ticket' => $staffTicket],
            'mod_staff_password_reset_approve' => ['c' => $staff],
            'mod_staff_client_signup' => ['c' => $client, 'staff' => $staff],
            // ClientFence core patch: the price change email previews and saves before its first send (BulkPrices::emailClients() gives `services`).
            'mod_order_price_changed' => ['c' => $client, 'services' => [['id' => 1, 'title' => 'Example Hosting', 'currency' => '', 'period' => '1M', 'old_total' => 10.0, 'new_total' => 12.0, 'discount' => 0.0, 'next_invoice' => date('Y-m-d', strtotime('+30 days')), 'unpaid_invoice_id' => null]]],
            default => [],
        };
    }

    /**
     * ClientFence core patch: an email is built on its site (ClientFence\Site): a staff email on the primary site, where
     * staff sign in; any other on `site` when supplied (a site key or null for the primary site), otherwise
     * on the site of the invoice, order, ticket or quote it is about, else of its client
     * (Site::forRecordStrict()); one with neither (a plain address) on the request's.
     * A staff email: to_staff or to_admin, or a staff template sent to a plain address (STAFF_TEMPLATES, mod_staff_*).
     * The record: `<type>` with an id (the API arrays), `<type>_id`, or the first of a `<type>s` list.
     * When that site is unavailable, the queue holds the template inputs until it can render on that site.
     */
    public function sendTemplate($data)
    {
        $site = null;
        if (!empty($data['to_staff']) || !empty($data['to_admin']) || (is_array($data) && self::isStaffTemplate((string) ($data['code'] ?? '')))) {
            $site = \ClientFence\Site::primary();
        } elseif (is_array($data)) {
            $field = static fn (mixed $list, int|string $key): mixed => is_array($list) ? ($list[$key] ?? null) : null;
            $types = array_key_exists('site', $data) ? ['site'] : ['invoice', 'order', 'ticket', 'quote', 'client'];
            foreach ($types as $type) {
                $id = $type === 'client' ? ($data['to_client'] ?? null)
                    : $field($data[$type] ?? null, 'id') ?? $data[$type . '_id'] ?? $field($field($data[$type . 's'] ?? null, 0), 'id');
                if ($type === 'site' || (is_numeric($id) && (int) $id > 0)) {
                    // ClientFence core patch: resolve the stored site before choosing an email template.
                    $storedSite = $data['site'] ?? null;
                    try {
                        $site = $type === 'site'
                            ? \ClientFence\Site::byKeyStrict($this->di, $storedSite)
                            : \ClientFence\Site::forRecordStrict($this->di, $type, (int) $id, $storedSite);
                    } catch (\ClientFence\SiteUnavailableException $e) {
                        // ClientFence core patch: a sign-in email asked for on the primary site goes out from there, where an account of a down site signs in (Site::emailAccounts()).
                        if (in_array($data['code'], self::SIGN_IN_LINK_TEMPLATES, true) && \ClientFence\Site::ofRequest($this->di)->key === null) {
                            $site = \ClientFence\Site::primary();

                            break;
                        }
                        if ($storedSite === null || in_array($data['code'], self::SIGN_IN_LINK_TEMPLATES, true)) {
                            throw $e;
                        }

                        // ClientFence core patch: render only after the owning site can answer its mail hooks.
                        $attachment = $data['attachment'] ?? null;
                        unset($data['attachment']);
                        $payload = $this->di['crypt']->encrypt(json_encode($data, JSON_THROW_ON_ERROR));
                        $queue = $this->_queue($data['to'] ?? '', '', $data['code'], $payload, client_id: $data['to_client'] ?? null, attachment: $attachment, persist: false);
                        $queue->setStatus(QueuedEmail::STATUS_TEMPLATE_WAIT);
                        $em = $this->di['em'];
                        $db = $em->getConnection();
                        $db->transactional(function () use ($em, $db, $queue, $storedSite): void {
                            $em->persist($queue);
                            $em->flush();
                            $db->update('email_queue', ['site' => $storedSite], ['id' => $queue->getId()]);
                        });

                        return true;
                    }

                    break;
                }
            }
        }

        return $site === null ? $this->sendTemplateOnSite($data) : \ClientFence\Site::within($this->di, $site, fn () => $this->sendTemplateOnSite($data));
    }

    private function sendTemplateOnSite($data, bool $deferred = false)
    {
        $required = [
            'code' => 'Template code not passed',
        ];
        $this->di['validator']->checkRequiredParamsForArray($required, $data);

        if (!isset($data['to']) && !isset($data['to_staff']) && !isset($data['to_client']) && !isset($data['to_admin'])) {
            throw new \ClientFence\InformationException('Receiver is not defined. Define to or to_client or to_staff or to_admin parameter');
        }
        $vars = $data;
        // ClientFence core patch: a Reply-To for this email only (ReplyTo.php), e.g. a ticket's help desk.
        $replyTo = isset($data['reply_to']) && is_string($data['reply_to']) ? $data['reply_to'] : null;
        unset($vars['reply_to']);
        // ClientFence core patch: `to_lang`, the language of a plain `to` address, is not a template variable.
        unset($vars['to_lang'], $vars['site']);
        // ClientFence core patch: keep the help desk recipient filter out of template data.
        unset($vars['to'], $vars['to_client'], $vars['to_staff'], $vars['to_staff_permission'], $vars['to_staff_record'], $vars['to_staff_helpdesk'], $vars['to_name'], $vars['from'], $vars['from_name'], $vars['to_admin'], $vars['client_billing_email']);
        unset($vars['default_description'], $vars['default_subject'], $vars['default_template'], $vars['code'], $vars['send_now'], $vars['throw_exceptions'], $vars['attachment']);

        // ClientFence core patch: API callers send 1/0 for these flags; sendMail() takes bool (a 1 threw a TypeError).
        $send_now = !$deferred && (bool) ($data['send_now'] ?? false);
        $throw_exceptions = (bool) ($data['throw_exceptions'] ?? false);
        $attachment = $data['attachment'] ?? null;
        // ClientFence core patch: page emails should arrive promptly while cron keeps its batch limit.
        $after_response = !$deferred && empty($this->di['is_cron']);

        $template = $this->getOrCreateTemplateByCode($data['code'], $data);

        // add additional variables to template
        if (isset($data['to_staff']) && $data['to_staff']) {
            $staffService = $this->di['mod_service']('staff');
            $groupIds = $this->templateGroupRepository->getGroupIdsForTemplate((int) $template->getId());
            $staffList = $groupIds === [] ? [] : $staffService->getAdminGroupMemberRepository()->getActiveStaffInGroups($groupIds);
            // ClientFence core patch: `to_staff_permission` [module, key] keeps a staff email to the staff who may act on it.
            if (isset($data['to_staff_permission'])) {
                [$module, $key] = $data['to_staff_permission'];
                $staffList = array_values(array_filter($staffList, fn (array $member): bool => $staffService->hasPermission($this->di['db']->load('Admin', (int) $member['id']), $module, $key)));
            }
            // ClientFence core patch: `to_staff_record` [type, id] keeps it to the staff who may view that record's site (Site::staffMayOpen()): the email takes the record out of the portal.
            if (isset($data['to_staff_record'])) {
                [$recordType, $recordId] = $data['to_staff_record'];
                $staffList = array_values(array_filter($staffList, fn (array $member): bool => \ClientFence\Site::staffMayOpen($this->di, (string) $recordType, (int) $recordId, 'view', (int) $member['id'])));
            }
            // ClientFence core patch: ticket emails respect help desk membership and staff email preferences.
            if (isset($data['to_staff_helpdesk'])) {
                [$helpdeskId, $onlyAdminIds] = $data['to_staff_helpdesk'];
                $staffList = array_values(array_filter($staffList, function (array $member) use ($helpdeskId, $onlyAdminIds): bool {
                    $adminId = (int) $member['id'];

                    return ($onlyAdminIds === null || in_array($adminId, $onlyAdminIds, true))
                        && \ClientFence\Mod\Support\TicketEmails::receives($this->di, $adminId, $helpdeskId);
                }));
            }
            $staff = ['list' => $staffList];
            if ($staffList !== []) {
                $vars['staff'] = $this->safeStaffTemplateVars($staffList[0]);
            }
        }

        // add additional variables to template
        $billingRecipient = null;
        if (isset($data['to_client']) && $data['to_client'] > 0) {
            $clientService = $this->di['mod_service']('client');
            $client = $clientService->get(['id' => $data['to_client']]);
            $customer = $clientService->toApiArray($client);
            $vars['c'] = $customer;
            $billingRecipient = $this->resolveClientBillingRecipient($client, $data['client_billing_email'] ?? null);
        }

        // send email to admins
        if (isset($data['to_admin']) && $data['to_admin'] > 0) {
            $admin = $this->di['em']->getRepository(Admin::class)->find((int) $data['to_admin']);
            if ($admin instanceof Admin && $admin->getId() !== null) {
                $oneStaff = [
                    'id' => $admin->getId(),
                    'email' => $admin->getEmail(),
                    'name' => $admin->getName(),
                    'signature' => $admin->getSignature(),
                    'timezone' => $admin->getTimezone(),
                ];
                $vars['c'] = $this->safeStaffTemplateVars($oneStaff);
            } else {
                throw new \ClientFence\InformationException('Admin not found');
            }
        }

        // ClientFence core patch: template previews must never retain sign-in credentials.
        $signInLink = in_array($data['code'], self::SIGN_IN_LINK_TEMPLATES, true);
        if (!$signInLink) {
            // ClientFence core patch: credentials and access links must stay out of saved template previews.
            // They are masked, not removed: previews and template checks render in strict mode.
            $maskSecrets = static function (array $values) use (&$maskSecrets): array {
                foreach ($values as $key => $value) {
                    if (is_array($value)) {
                        $values[$key] = $maskSecrets($value);
                    } elseif (in_array($key, ['transfer_code', 'api_key', 'license_key', 'password', 'pass', 'hash', 'access_hash'], true)) {
                        $values[$key] = '********';
                    }
                }

                return $values;
            };
            $this->setVars($template, $maskSecrets($vars));
        }

        // do not send inactive template
        if (!$template->isEnabled()) {
            return false;
        }
        $systemService = $this->di['mod_service']('system');

        // ClientFence core patch (0.8.9 port): queued email uses the recipient's date context.
        $recipientTimezone = null;
        if (isset($customer) && !empty($customer['timezone'])) {
            $recipientTimezone = (string) $customer['timezone'];
        } elseif (isset($oneStaff) && !empty($oneStaff['timezone'] ?? null)) {
            $recipientTimezone = (string) $oneStaff['timezone'];
        }
        // ClientFence core patch: without the recipient's time zone, the system's (as cron sends), not that of the staff member who triggered it.
        $systemTimezone = (string) Config::getProperty('i18n.timezone', 'UTC');
        $recipientTimezone ??= $systemTimezone;

        // ClientFence core patch: the recipient's language if it is turned on (the client's, or `to_lang` for a
        // plain address such as an authorized user), else the default; staff get the default language (WHMCS).
        $wanted = isset($staff) || isset($oneStaff) ? null : (isset($customer) ? ($customer['lang'] ?? null) : ($data['to_lang'] ?? null));
        $recipientLocale = $this->recipientLocale($wanted);

        [$subject, $content] = $this->_parse($template, $vars, $recipientTimezone, $recipientLocale);

        $emailMod = $this->di['mod']('email');
        $emailSettings = $emailMod->getConfig();

        $customEmail = $emailSettings['from_email'] ?? '';
        $customName = $emailSettings['from_name'] ?? '';

        $companyEmail = $systemService->getParamValue('company_email');
        $companyName = $systemService->getParamValue('company_name');

        // ClientFence core patch: the sender of the email's site (SiteMail), unless the caller names one.
        $siteSender = SiteMail::presentation($this->di);
        $from = $data['from'] ?? $siteSender['from_email'] ?? (!empty($customEmail) ? $customEmail : $companyEmail);
        $from_name = $data['from_name'] ?? $siteSender['from_name'] ?? (!empty($customName) ? $customName : $companyName);
        // ClientFence core patch: an importing help desk's ticket emails come from its Email, as WHMCS sends from the department address.
        if (!isset($data['from']) && isset($data['ticket']['id'])) {
            $sender = MailImport::sender($this->di, (int) $data['ticket']['id']);
            if ($sender !== null) {
                $from = $sender['email'];
                $from_name = mb_substr(trim($from_name . ' ' . $sender['name']), 0, 255);
                $replyTo ??= $from;
            }
        }

        $sent = false;

        if (!$from) {
            throw new \ClientFence\InformationException('The "from" email address cannot be empty');
        }

        if (isset($staff)) {
            foreach ($staff['list'] as $staff) {
                $staffVars = $vars;
                $staffVars['staff'] = $this->safeStaffTemplateVars($staff);
                $staffTimezone = !empty($staff['timezone'] ?? null) ? (string) $staff['timezone'] : $systemTimezone;
                [$subject, $content] = $this->_parse($template, $staffVars, $staffTimezone, $recipientLocale);

                $to = $staff['email'];
                $to_name = $staff['name'];
                $sent = $this->sendMail($to, $from, $subject, $content, $to_name, $from_name, null, $staff['id'], $send_now, $throw_exceptions, $attachment, sensitive: $signInLink, after_response: $after_response);
            }
        } elseif (isset($oneStaff)) {
            $to = $oneStaff['email'];
            $to_name = $oneStaff['name'];
            $sent = $this->sendMail($to, $from, $subject, $content, $to_name, $from_name, null, $oneStaff['id'], $send_now, $throw_exceptions, $attachment, sensitive: $signInLink, after_response: $after_response);
        } elseif (isset($customer)) {
            // A generic `to` is ignored for client-bound emails so their
            // rendered data cannot be redirected to an arbitrary recipient.
            $to = $billingRecipient ?? $customer['email'];
            $to_name = $customer['first_name'] . ' ' . $customer['last_name'];
            // ClientFence core patch: emails with a sign-in link stay out of the account's email history,
            // which authorized users may read (a password reset link there hands over the owner login).
            $historyClientId = $signInLink ? null : $customer['id'];
            $sent = $this->sendMail($to, $from, $subject, $content, $to_name, $from_name, $historyClientId, null, $send_now, $throw_exceptions, $attachment, $replyTo, sensitive: $signInLink, after_response: $after_response);
            // ClientFence core patch: contact copies: the account's contacts who get this kind of email
            // (Client/Contacts.php); a failed copy never fails the email itself.
            $copies = \ClientFence\Mod\Client\Contacts::copies($this->di, (int) $customer['id'], (string) $data['code'], (string) $to);
            // ClientFence core patch: copy eligible openers and ticket CCs only on client mail, since guest mail has a private link.
            if (isset($data['ticket']['id']) && in_array($data['code'], ['mod_support_ticket_open', 'mod_support_ticket_staff_open', 'mod_support_ticket_staff_reply'], true)) {
                $recipients = array_map(strtolower(...), array_column($copies, 'email'));
                $recipients[] = strtolower(trim($to));
                $ticketId = (int) $data['ticket']['id'];
                try {
                    $opener = $this->di['em']->getConnection()->fetchAssociative(
                        'SELECT COALESCE(o.email, u.email) AS email, l.owner, l.permissions
                         FROM support_ticket t JOIN support_ticket_author a ON a.ticket_id = t.id
                         JOIN client_user u ON u.id = a.user_id
                         JOIN client_user_account l ON l.user_id = u.id AND l.client_id = t.client_id
                         JOIN client c ON c.id = t.client_id
                         LEFT JOIN client o ON o.id = u.own_client_id
                         WHERE t.id = ? AND u.status = ? AND c.status IN (?, ?)
                           AND a.message_id = (SELECT MIN(m.id) FROM support_ticket_message m WHERE m.support_ticket_id = t.id)',
                        [$ticketId, 'active', ...Client::OPEN],
                    );
                } catch (\Doctrine\DBAL\Exception $e) {
                    $opener = false;
                    $this->di['logger']->setChannel('email')->warning('Ticket opener copy not sent: ' . $e->getMessage());
                }
                try {
                    $cc = \ClientFence\Mod\Support\TicketCc::list($this->di, $ticketId);
                    if ($opener !== false && ((int) $opener['owner'] === 1 || in_array('tickets', explode(',', (string) $opener['permissions']), true))) {
                        $cc[] = strtolower(trim($opener['email']));
                    }
                    // Our own addresses (help desk, staff, company, this email's sender) never get copies, however they reached the list.
                    foreach (array_diff(array_unique($cc), $recipients, [strtolower(trim((string) $from))], \ClientFence\Mod\Support\MailImport::ownAddresses($this->di)) as $address) {
                        $copies[] = ['email' => $address, 'name' => null];
                    }
                } catch (\Doctrine\DBAL\Exception $e) {
                    $this->di['logger']->setChannel('email')->warning('Ticket CC copies not sent: ' . $e->getMessage());
                }
            }
            foreach ($copies as $contact) {
                try {
                    $this->sendMail($contact['email'], $from, $subject, $content, $contact['name'], $from_name, $historyClientId, null, $send_now, false, $attachment, $replyTo, sensitive: $signInLink, after_response: $after_response);
                } catch (\Throwable $e) {
                    $this->di['logger']->setChannel('email')->warning('Contact copy not sent: ' . $e->getMessage());
                }
            }
        } else {
            $to = $data['to'];
            $to_name = $data['to_name'] ?? null;
            $sent = $this->sendMail($to, $from, $subject, $content, $to_name, $from_name, null, null, $send_now, $throw_exceptions, $attachment, $replyTo, sensitive: $signInLink, after_response: $after_response);
        }

        return $sent;
    }

    // The only permitted alternate recipient for a client-bound email is the
    // client's own stored billing address. Anything else falls back to null.
    private function resolveClientBillingRecipient(Client $client, mixed $requested): ?string
    {
        if (!is_string($requested) || trim($requested) === '') {
            return null;
        }

        $stored = trim((string) $client->getBillingEmail());
        $requested = trim($requested);

        if ($stored === '' || filter_var($requested, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        if (strcasecmp($stored, $requested) !== 0) {
            $this->di['logger']->warning('Ignoring client_billing_email override that does not match the stored billing address');

            return null;
        }

        return $requested;
    }

    private function safeStaffTemplateVars(array $staff): array
    {
        return [
            'id' => $staff['id'],
            'email' => $staff['email'],
            'name' => $staff['name'],
            'signature' => $staff['signature'],
        ];
    }

    /**
     * @param array{content: string, name: string, mime?: string}|null $attachment a file to attach to the email, e.g. a generated invoice PDF
     * @param int $priority ClientFence core patch (CF-739): the queue sends the highest first; -1 for a mailing, as other mail has 1 and, once it failed, 0
     */
    public function sendMail($to, $from, $subject, $content, $to_name = null, $from_name = null, $client_id = null, $admin_id = null, bool $send_now = false, bool $throw_exceptions = false, ?array $attachment = null, ?string $reply_to = null, ?string $unsubscribe = null, bool $sensitive = false, bool $after_response = false, int $priority = 1): bool
    {
        // ClientFence core patch: sign-in emails are sent at once and never stored: staff can read the queue.
        $email = $this->_queue($to, $from, $subject, $content, $to_name, $from_name, $client_id, $admin_id, $attachment, !$sensitive, $priority);
        if ($reply_to !== null && !$sensitive) {
            ReplyTo::remember($this->di, (int) $email->getId(), $reply_to);
        }
        // ClientFence core patch: the one-click unsubscribe link of a marketing email (Client/Privacy.php).
        if ($unsubscribe !== null) {
            \ClientFence\Mod\Client\Privacy::rememberUnsubscribe($this->di, (int) $email->getId(), $unsubscribe);
        }
        if ($send_now || $sensitive) {
            $this->_sendFromQueue($email, $throw_exceptions, $sensitive);
        } elseif ($after_response) {
            self::$queuedAfterResponse[] = (int) $email->getId();
            // ClientFence core patch: finish the response before sending its queued emails.
            if (count(self::$queuedAfterResponse) === 1) {
                register_shutdown_function(function (): void {
                    if (function_exists('fastcgi_finish_request')) {
                        fastcgi_finish_request();
                    } elseif (function_exists('litespeed_finish_request')) {
                        litespeed_finish_request();
                    }
                    $this->sendQueuedAfterResponse();
                });
            }
        }

        return true;
    }

    // ClientFence core patch: cap shutdown work so excess emails stay queued for cron.
    public function sendQueuedAfterResponse(): void
    {
        $ids = array_slice(self::$queuedAfterResponse, 0, 20);
        self::$queuedAfterResponse = [];

        foreach ($ids as $id) {
            $email = $this->getQueuedEmailRepository()->find($id);
            if ($email instanceof QueuedEmail) {
                $this->_sendFromQueue($email);
            }
        }
    }

    private function _getDefaults($data): array
    {
        $code = $data['code'];

        $enabled = 0;
        $subject = $data['default_subject'] ?? ucwords(str_replace('_', ' ', $code));
        $content = $data['default_template'] ?? $this->_getVarsString();
        $description = $data['default_description'] ?? null;

        $matches = [];
        if (preg_match('/mod_([a-zA-Z0-9]+)_([a-zA-Z0-9]+)/i', (string) $code, $matches)) {
            $mod = $matches[1];
        } else {
            $mod = 'custom';
        }

        $path = Path::join(PATH_MODS, ucfirst($mod), 'templates/email', "{$code}.html.twig");

        if ($this->filesystem->exists($path)) {
            $tpl = $this->filesystem->readFile($path);

            $ms = [];
            preg_match('#{%.?block subject.?%}((.*?)+){%.?endblock.?%}#', $tpl, $ms);
            if (isset($ms[1])) {
                $subject = $ms[1];
            }

            $mc = [];
            preg_match('/{%.?block content.?%}((.*?\n)+){%.?endblock.?%}/m', $tpl, $mc);
            if (isset($mc[1])) {
                $content = $mc[1];
                $enabled = 1;
            }
        }

        return [$subject, $content, $description, $enabled, $mod];
    }

    private function getDefaultTemplate(string $code, array $data = []): ?array
    {
        $path = $this->getDefaultTemplatePath($code);
        if ($path === null) {
            return null;
        }

        [$subject, $content, $description, $enabled, $category] = $this->_getDefaults(array_merge($data, ['code' => $code]));

        return [
            'action_code' => $code,
            'category' => $category,
            'subject' => $subject,
            'content' => $content,
            'description' => $description,
            'enabled' => $enabled,
        ];
    }

    public function hasDefaultTemplate(string $code): bool
    {
        return $this->getDefaultTemplatePath($code) !== null;
    }

    private function getDefaultTemplatePath(string $code): ?string
    {
        $matches = [];
        if (!preg_match('/mod_([a-zA-Z0-9]+)_([a-zA-Z0-9]+)/i', $code, $matches)) {
            return null;
        }

        $module = ucfirst($matches[1]);
        $path = Path::join(PATH_MODS, $module, 'templates/email', "{$code}.html.twig");

        return $this->filesystem->exists($path) ? $path : null;
    }

    private function isCustomTemplate(EmailTemplate $template): bool
    {
        return $template->isCustom();
    }

    private function createBuiltinTemplateRecord(string $code, array $default): EmailTemplate
    {
        $template = new EmailTemplate($code);
        $template->setCategory($default['category'])
            ->setDescription($default['description'])
            ->setEnabled((bool) $default['enabled'])
            ->setIsCustom(false)
            ->setIsOverridden(false)
            ->setSubject($default['subject'])
            ->setContent($default['content']);

        $em = $this->di['em'];
        $em->persist($template);
        $em->flush();

        if ($default['category'] === 'staff') {
            $this->assignAllGroupsToTemplate($template);
        }

        return $template;
    }

    /**
     * Assigns every currently existing staff group to a freshly created staff
     * notification template, so it reaches everyone by default until an admin
     * narrows it down.
     */
    private function assignAllGroupsToTemplate(EmailTemplate $template): void
    {
        $groups = $this->di['mod_service']('staff')->getAdminGroupRepository()->findAll();

        foreach ($groups as $group) {
            $this->di['em']->persist(new EmailTemplateGroup($template, (int) $group->getId()));
        }

        $this->di['em']->flush();
    }

    private function createTemplateRecordFromData(string $code, array $data): EmailTemplate
    {
        $default = $this->getDefaultTemplate($code, $data);
        if ($default !== null) {
            return $this->createBuiltinTemplateRecord($code, $default);
        }

        [$subject, $content, $description, $enabled, $category] = $this->_getDefaults($data);

        $template = new EmailTemplate($code);
        $template->setCategory($category)
            ->setEnabled((bool) $enabled)
            ->setDescription($description)
            ->setSubject($subject)
            ->setContent($content)
            ->setIsCustom(true);

        $em = $this->di['em'];
        $em->persist($template);
        $em->flush();

        return $template;
    }

    private function getOrCreateTemplateByCode(string $code, array $data = []): EmailTemplate
    {
        $template = $this->getTemplateRepository()->findOneByActionCode($code);
        if ($template instanceof EmailTemplate) {
            $default = $this->getDefaultTemplate($code, $data);
            if ($default !== null && !$this->isCustomTemplate($template)) {
                $this->syncBuiltinTemplate($template, $default);
            }

            return $template;
        }

        return $this->createTemplateRecordFromData($code, $data);
    }

    private function syncBuiltinTemplate(EmailTemplate $template, array $default): void
    {
        $updated = false;

        if (($template->getCategory() === null || $template->getCategory() === '') && $default['category'] !== null) {
            $template->setCategory($default['category']);
            $updated = true;
        }

        if (($template->getDescription() === null || $template->getDescription() === '') && $default['description'] !== null) {
            $template->setDescription($default['description']);
            $updated = true;
        }

        if (!$template->isOverridden()) {
            if ($template->getSubject() !== $default['subject']) {
                $template->setSubject($default['subject']);
                $updated = true;
            }
            if ($template->getContent() !== $default['content']) {
                $template->setContent($default['content']);
                $updated = true;
            }
        }

        if ($updated) {
            $this->di['em']->flush();
        }
    }

    private function resetBuiltinTemplate(EmailTemplate $template, array $default): void
    {
        $template->setSubject($default['subject'])
            ->setContent($default['content'])
            ->setIsOverridden(false)
            ->clearError();
    }

    private function getEffectiveTemplateParts(EmailTemplate $template): array
    {
        if ($this->isCustomTemplate($template)) {
            return [$template->getSubject() ?? '', $template->getContent() ?? ''];
        }

        if ($template->getSubject() !== null && $template->getContent() !== null) {
            return [$template->getSubject(), $template->getContent()];
        }

        $default = $this->getDefaultTemplate($template->getActionCode());
        if ($default !== null) {
            $subject = $template->getSubject() ?? $default['subject'];
            $content = $template->getContent() ?? $default['content'];

            return [$subject ?? '', $content ?? ''];
        }

        return [$template->getSubject() ?? '', $template->getContent() ?? ''];
    }

    private function _queue($to, $from, $subject, $content, $to_name = null, $from_name = null, $client_id = null, $admin_id = null, ?array $attachment = null, bool $persist = true, int $priority = 1): QueuedEmail
    {
        $em = $this->di['em'];

        $queue = new QueuedEmail();
        $queue->setRecipient((string) $to);
        $queue->setSender((string) $from);
        // ClientFence core patch: the subject fits its column (255); a longer one (a long ticket subject plus the
        // prefix) failed the flush and closed the database session for everything after it.
        $queue->setSubject(mb_substr((string) $subject, 0, 255));
        $queue->setContent((string) $content);
        $queue->setToName($to_name !== null ? (string) $to_name : null);
        $queue->setFromName($from_name !== null ? (string) $from_name : null);
        $queue->setClientId($client_id !== null ? (int) $client_id : null);
        $queue->setAdminId($admin_id !== null ? (int) $admin_id : null);
        $queue->setStatus(QueuedEmail::STATUS_PENDING);
        $queue->setPriority($priority);
        $queue->setTries(0);

        if ($attachment !== null && isset($attachment['content'], $attachment['name'])) {
            $queue->setAttachmentName((string) $attachment['name']);
            $queue->setAttachmentContent((string) $attachment['content']);
            $queue->setAttachmentMime((string) ($attachment['mime'] ?? 'application/octet-stream'));
        }

        if ($persist) {
            $em->persist($queue);
            $em->flush();
        }

        return $queue;
    }

    private function _getVarsString(): string
    {
        $str = '{% apply markdown_to_html %}' . PHP_EOL . PHP_EOL;
        $str .= 'This email template was automatically generated by ClientFence.   ' . PHP_EOL;
        $str .= 'Template is ready to be modified.   ' . PHP_EOL;
        $str .= 'Email templates support a limited sandboxed Twig environment.   ' . PHP_EOL;
        $str .= 'Use variables passed to the template together with the available globals such as **guest.system_company**, **guest.system_email**, and **ClientFenceVersion**.' . PHP_EOL . PHP_EOL;
        $str .= 'Example values available in email templates:' . PHP_EOL . PHP_EOL;
        $str .= '{{ ClientFenceVersion }}' . PHP_EOL . PHP_EOL;
        $str .= '{{ guest.system_company.name }}' . PHP_EOL . PHP_EOL;
        $str .= '{{ guest.system_email.signature }}' . PHP_EOL . PHP_EOL;
        $str .= "{{ 'now'|date('Y-m-d') }}" . PHP_EOL . PHP_EOL;

        return $str . '{% endapply %}';
    }

    /**
     * ClientFence core patch: an email's message inside the email layout (Layout.php, CF-234). A layout the staff
     * changed that fails to render sends the built-in one, so a mistake there never stops the emails.
     */
    public function renderMessage(string $content, array $vars, ?string $timezone = null, ?string $locale = null): string
    {
        $systemService = $this->di['mod_service']('System');
        $layout = $this->getLayout();
        try {
            return self::darkCode($systemService->renderEmailTplString(Layout::wrap($content, $layout), $vars, $timezone, $locale));
        } catch (\ClientFence\Exception $e) {
            if ($layout === Layout::defaults() || Layout::isPage($content)) {
                throw $e;
            }
            $this->di['logger']->setChannel('email')->warning('The email layout failed, the built-in layout was used: ' . $e->getMessage());

            return self::darkCode($systemService->renderEmailTplString(Layout::wrap($content, Layout::defaults()), $vars, $timezone, $locale));
        }
    }

    /** ClientFence core patch (CF-451): code blocks in an email are dark, as on the ticket page; inline styles, as mail apps drop most CSS. */
    private static function darkCode(string $html): string
    {
        // Also a <pre class="..."> (WHMCS and editor code blocks); one with its own style is left alone.
        return (string) preg_replace('/<pre((?:\s(?![^>]*\bstyle\s*=)[^>]*)?)>(\s*<code)/i', '<pre$1 style="margin:0 0 16px; padding:12px 16px; background-color:#161b22; color:#e6edf3; border-radius:6px; font-family:Consolas, Menlo, monospace; font-size:13px; line-height:20px; white-space:pre-wrap; direction:ltr; text-align:left;">$2', $html);
    }

    /**
     * ClientFence core patch: HTML built by code (a staff member's message, an alert) inside the email layout;
     * $audience picks the footer links (Layout.php).
     */
    public function renderHtmlInLayout(string $html, string $audience = 'client', array $vars = []): string
    {
        $render = fn (): string => $this->renderMessage("{% set email_audience = '" . $audience . "' %}{{ email_body }}", ['email_body' => new \Twig\Markup($html, 'UTF-8')] + $vars);

        // ClientFence core patch: a staff email on the primary site, where staff sign in (ClientFence\Site).
        return $audience === 'staff' ? \ClientFence\Site::within($this->di, \ClientFence\Site::primary(), $render) : $render();
    }

    /**
     * The email layout in use (empty settings are the built-in default).
     *
     * @return array{layout_header: string, layout_footer: string, layout_css: string}
     */
    public function getLayout(): array
    {
        return Layout::fromConfig($this->di['mod']('email')->getConfig());
    }

    /**
     * Saves the email layout; a part left empty or equal to the default is stored empty, so it follows the default.
     */
    public function saveLayout(array $data): bool
    {
        $defaults = Layout::defaults();
        $norm = static fn (string $text): string => trim(str_replace("\r\n", "\n", $text));
        $layout = [];
        foreach (Layout::KEYS as $key) {
            $value = is_string($data[$key] ?? null) ? $data[$key] : '';
            $layout[$key] = $norm($value) === $norm($defaults[$key]) ? '' : $value;
        }
        $system = $this->di['mod_service']('System');
        try {
            // No line number in the error: the wrapper's own lines would shift it.
            $system->checkEmailTplSyntax(Layout::wrap('', Layout::fromConfig($layout)), false);
        } catch (\ClientFence\InformationException $e) {
            // Name the box with its own line: the only box that fails alone (an unclosed {{ fails alone with another
            // message), else the one that fails alone with this same error (a tag opened in one box and closed in
            // another: neither is named).
            $failing = [];
            foreach (['layout_header' => __trans('Header'), 'layout_footer' => __trans('Footer'), 'layout_css' => __trans('CSS')] as $key => $label) {
                try {
                    $system->checkEmailTplSyntax($layout[$key], false);
                } catch (\ClientFence\InformationException $part) {
                    $failing[$key] = [$label, $part->getMessage() === $e->getMessage()];
                }
            }
            $named = count($failing) === 1 ? array_key_first($failing) : array_search(true, array_map(fn ($f) => $f[1], $failing), true);
            if ($named !== false) {
                try {
                    $system->checkEmailTplSyntax($layout[$named]);
                } catch (\ClientFence\InformationException $lined) {
                    throw new \ClientFence\InformationException(':box: :error', [':box' => $failing[$named][0], ':error' => $lined->getMessage()]);
                }
            }

            throw $e;
        }

        $extension = $this->di['mod_service']('extension');
        $extension->setConfig(array_merge($extension->getConfig('mod_email'), $layout, ['ext' => 'mod_email']));

        return true;
    }

    private function _parse(EmailTemplate $template, array $vars, ?string $timezone = null, ?string $locale = null): array
    {
        $systemService = $this->di['mod_service']('System');
        [$subjectTemplate, $contentTemplate] = $this->getEffectiveTemplateParts($template);

        // ClientFence core patch: the site's own version of the template (SiteMail) in the recipient's language; one that
        // fails to render sends the core's text below.
        $siteVersion = SiteMail::template($this->di, $template->getActionCode(), $locale ?? $this->recipientLocale(null));
        if ($siteVersion !== null) {
            try {
                return [$systemService->renderEmailSubjectString($siteVersion[0], $vars, $timezone, $locale), $this->renderMessage($siteVersion[1], $vars, $timezone, $locale)];
            } catch (\ClientFence\Exception $e) {
                $this->di['logger']->setChannel('email')->warning(sprintf('Email template "%s": the version of site %s failed, the core text was sent: %s', $template->getActionCode(), \ClientFence\Site::current($this->di)->key, $e->getMessage()));
                // ClientFence core patch: a broken site template uses the shipped text before any global edits.
                $default = $this->getDefaultTemplate($template->getActionCode());
                if ($default !== null) {
                    return [
                        $systemService->renderEmailSubjectString($default['subject'], $vars, $timezone, $locale),
                        $this->renderMessage($default['content'], $vars, $timezone, $locale),
                    ];
                }
            }
        }

        // ClientFence core patch: the template's version in the recipient's language when it has one (Translations.php);
        // a version that fails to render sends the default text and records the error on the template, which only a
        // save or the template check clears while the template has versions.
        $versions = Translations::forTemplate($this->di, (int) $template->getId());
        $versionError = null;
        $version = $locale === null ? null : ($versions[$locale] ?? null);
        if ($version !== null) {
            try {
                $pc = $this->renderMessage($version['content'], $vars, $timezone, $locale);
                $ps = $systemService->renderEmailSubjectString($version['subject'], $vars, $timezone, $locale);

                return [$ps, $pc];
            } catch (\ClientFence\Exception $e) {
                $versionError = $locale . ': ' . $e->getMessage();
                $this->di['logger']->setChannel('email')->warning(sprintf('Email template "%s": the %s version failed, the default text was sent: %s', $template->getActionCode(), $locale, $e->getMessage()));
            }
        }

        try {
            $pc = $this->renderMessage($contentTemplate, $vars, $timezone, $locale);
            $ps = $systemService->renderEmailSubjectString($subjectTemplate, $vars, $timezone, $locale);

            if ($versionError !== null) {
                $template->setLastError($versionError);
                $template->setErrorCheckedAt(new \DateTimeImmutable());
                $this->di['em']->flush();
            } elseif ($versions === [] && $template->hasError()) {
                $template->clearError();
                $this->di['em']->flush();
            }

            return [$ps, $pc];
        } catch (\ClientFence\Exception $e) {
            $template->setLastError($e->getMessage());
            $template->setErrorCheckedAt(new \DateTimeImmutable());
            $this->di['em']->flush();

            throw $e;
        }
    }

    public function resend(ActivityClientEmail $email): bool
    {
        $extensionService = $this->di['mod_service']('extension');
        if ($extensionService->isExtensionActive('mod', 'demo')) {
            return false;
        }

        if (Environment::isTesting()) {
            // @phpstan-ignore if.alwaysFalse
            if (DEBUG) {
                $this->di['logger']->setChannel('email')->info('Skipping email sending in test environment');
            }

            return true;
        }

        // ClientFence core patch: guest and staff emails have no client for a recipient name.
        $to_name = '';
        if ($email->getClientId() !== null) {
            $clientService = $this->di['mod_service']('client');
            $customer = $clientService->get(['id' => $email->getClientId()]);
            $customer = $clientService->toApiArray($customer);
            $to_name = $customer['first_name'] . ' ' . $customer['last_name'];
        }

        $systemService = $this->di['mod_service']('system');
        // ClientFence core patch: a logged email is queued again on the site it was built on (its own, else its client's: ClientFence\Site::keySql()), with that site's sender name and transport (SiteMail).
        // Its own site also without a strict primary site: the copy leaves as the email it repeats did.
        $send = function () use ($email, $to_name, $systemService): void {
            $from_name = SiteMail::presentation($this->di)['from_name'] ?? $systemService->getParamValue('company_name');
            $this->sendMail($email->getRecipients(), $email->getSender(), $email->getSubject(), $email->getContentHtml(), $to_name, $from_name, $email->getClientId(), null, false, false, $this->loggedAttachmentToArray($email));
        };
        $active = \ClientFence\Site::active($this->di);
        $key = $active ? $this->di['dbal']->fetchOne('SELECT ' . \ClientFence\Site::keySql($this->di, 'e.site', 'c.site') . ' FROM activity_client_email e LEFT JOIN client c ON c.id = e.client_id WHERE e.id = ?', [(int) $email->getId()]) : null;
        // On the email's own site (no key: the primary site's), never the request's.
        if ($active) {
            \ClientFence\Site::within($this->di, \ClientFence\Site::byKey($this->di, is_string($key) ? $key : null), $send);
        } else {
            $send();
        }

        $this->di['logger']->info('Resent email #%s', $email->getId());

        return true;
    }

    /**
     * @return array{content: string, name: string, mime: string}|null
     */
    private function loggedAttachmentToArray(ActivityClientEmail $email): ?array
    {
        $content = $email->getAttachmentContent();
        if ($content === null) {
            return null;
        }

        return [
            'content' => $content,
            'name' => $email->getAttachmentName() ?? 'attachment',
            'mime' => $email->getAttachmentMime() ?? 'application/octet-stream',
        ];
    }

    public function templateToApiArray(EmailTemplate $template, bool $deep = false): array
    {
        $isCustom = $this->isCustomTemplate($template);
        [$subject, $content] = $this->getEffectiveTemplateParts($template);

        $isOverridden = false;
        if (!$isCustom) {
            $isOverridden = $template->isOverridden();
        }

        $data = [
            'id' => $template->getId(),
            'action_code' => $template->getActionCode(),
            'category' => $template->getCategory(),
            'enabled' => $template->isEnabled(),
            'subject' => $subject,
            'description' => $template->getDescription(),
            'is_custom' => $isCustom,
            'has_default' => !$isCustom && $this->hasDefaultTemplate($template->getActionCode()),
            'is_overridden' => $isOverridden,
        ];
        if ($deep) {
            $data['content'] = $content;
            $data['vars'] = $this->getVars($template);
            $data['subject_override'] = $isCustom ? null : $template->getSubject();
            $data['content_override'] = $isCustom ? null : $template->getContent();
            $data['has_error'] = $template->hasError();
            $data['last_error'] = $template->getLastError();
            // ClientFence core patch: the language versions (lang => subject, content) and the language of the default text.
            $data['translations'] = Translations::forTemplate($this->di, (int) $template->getId());
            $data['default_locale'] = (string) Config::getProperty('i18n.locale', 'en_US');
        }

        return $data;
    }

    private function templateRowToApiArray(array $template): array
    {
        $actionCode = (string) ($template['action_code'] ?? '');
        $isCustom = (bool) ($template['is_custom'] ?? false);
        $isOverridden = !$isCustom && (bool) ($template['is_overridden'] ?? false);
        $default = (!$isCustom && $actionCode !== '') ? $this->getDefaultTemplate($actionCode) : null;

        $subject = $template['subject'] ?? null;
        $description = $template['description'] ?? null;
        $category = $template['category'] ?? null;

        if ($default !== null) {
            $category ??= $default['category'];
            $description ??= $default['description'];

            if (!$isOverridden || $subject === null || $subject === '') {
                $subject = $default['subject'];
            }
        }

        return [
            'id' => $template['id'] ?? null,
            'action_code' => $actionCode,
            'category' => $category,
            'enabled' => (bool) ($template['enabled'] ?? false),
            'subject' => $subject ?? '',
            'description' => $description,
            'is_custom' => $isCustom,
            'has_default' => !$isCustom && $default !== null,
            'is_overridden' => $isOverridden,
            'has_error' => !empty($template['last_error']),
            'last_error' => $template['last_error'] ?? null,
        ];
    }

    public function updateTemplate(EmailTemplate $template, $enabled = null, $category = null, $subject = null, $content = null, ?array $translations = null): bool
    {
        if (isset($enabled)) {
            $template->setEnabled((bool) $enabled);
        }

        if (isset($category)) {
            $template->setCategory($category);
        }

        $systemService = $this->di['mod_service']('System');
        $vars = $this->getVars($template);

        $isCustom = $this->isCustomTemplate($template);
        $default = $isCustom ? null : $this->getDefaultTemplate($template->getActionCode());

        if (isset($subject)) {
            $vars['_tpl'] = $subject;
            $systemService->renderEmailTplString($subject, $vars);
            $template->setSubject($subject);
        }

        if (isset($content)) {
            $vars['_tpl'] = $content;
            $systemService->renderEmailTplString($content, $vars);
            $template->setContent($content);
        }

        // ClientFence core patch: `translations` replaces the template's language versions (null keeps them).
        if ($translations !== null) {
            Translations::save($this->di, (int) $template->getId(), $translations);
        }

        $template->clearError();

        if (!$isCustom && $default !== null) {
            // ClientFence core patch: compare like saveLayout(); the editor's textarea drops a leading newline and forms send CRLF.
            $norm = static fn (?string $text): string => trim(str_replace("\r\n", "\n", (string) $text));
            $matches = $norm($template->getSubject()) === $norm($default['subject']) && $norm($template->getContent()) === $norm($default['content']);
            if ($matches) {
                $template->setSubject($default['subject'])->setContent($default['content']);
            }
            $template->setIsOverridden(!$matches);
        }

        $this->di['em']->flush();
        $this->di['logger']->info('Updated email template #%s', $template->getId());

        return true;
    }

    /**
     * @return int[]
     */
    public function getTemplateGroupIds(EmailTemplate $template): array
    {
        return $this->templateGroupRepository->getGroupIdsForTemplate((int) $template->getId());
    }

    public function addTemplateToGroup(EmailTemplate $template, int $groupId): bool
    {
        $group = $this->di['mod_service']('staff')->getAdminGroupRepository()->find($groupId);
        if ($group === null) {
            throw new \ClientFence\InformationException('Staff group not found');
        }

        if ($this->templateGroupRepository->findAssociation((int) $template->getId(), $groupId) instanceof EmailTemplateGroup) {
            return true;
        }

        $this->di['em']->persist(new EmailTemplateGroup($template, $groupId));
        $this->di['em']->flush();

        $this->di['logger']->info('Assigned email template #%s to staff group #%s', $template->getId(), $groupId);

        return true;
    }

    public function removeTemplateFromGroup(EmailTemplate $template, int $groupId): bool
    {
        $association = $this->templateGroupRepository->findAssociation((int) $template->getId(), $groupId);
        if (!$association instanceof EmailTemplateGroup) {
            return true;
        }

        $this->di['em']->remove($association);
        $this->di['em']->flush();

        $this->di['logger']->info('Removed email template #%s from staff group #%s', $template->getId(), $groupId);

        return true;
    }

    public function resetTemplateByCode($code): bool
    {
        $default = $this->getDefaultTemplate((string) $code);
        if ($default === null) {
            throw new \ClientFence\Exception('Email template :code does not have a file-backed default', [':code' => $code]);
        }

        $template = $this->getOrCreateTemplateByCode((string) $code, ['code' => $code]);
        if ($this->isCustomTemplate($template)) {
            throw new \ClientFence\Exception('Custom email template :code cannot be reset to a default', [':code' => $code]);
        }

        $this->resetBuiltinTemplate($template, $default);
        $this->di['em']->flush();
        $this->di['logger']->info('Reset email template: %s', $template->getActionCode());

        return true;
    }

    public function templateCreate($actionCode, $subject, $content, $enabled = 0, $category = null): EmailTemplate
    {
        $systemService = $this->di['mod_service']('System');

        $vars = $this->getTemplateVarDefaults((string) $actionCode, true);
        if ($subject !== null && $subject !== '') {
            $systemService->renderEmailTplString($subject, $vars);
        }

        if ($content !== null && $content !== '') {
            $systemService->renderEmailTplString($content, $vars);
        }

        $template = new EmailTemplate($actionCode);
        $template->setSubject($subject)
            ->setEnabled((bool) $enabled)
            ->setCategory($category)
            ->setContent($content)
            ->setIsCustom(true);

        $em = $this->di['em'];
        $em->persist($template);
        $em->flush();

        $this->di['logger']->info('Added new email template #%s', $template->getId());

        return $template;
    }

    public function templateBatchGenerate(): bool
    {
        return $this->syncFileBackedTemplates();
    }

    public function templateBatchRegenerate(): bool
    {
        $regenerated = 0;

        foreach ($this->getTemplateRepository()->findAll() as $template) {
            if ($this->isCustomTemplate($template)) {
                continue;
            }

            $default = $this->getDefaultTemplate($template->getActionCode());
            if ($default === null) {
                continue;
            }

            $this->resetBuiltinTemplate($template, $default);
            ++$regenerated;
        }

        $this->di['em']->flush();
        $this->di['logger']->info(sprintf('Regenerated %d existing file-backed email templates.', $regenerated));

        return true;
    }

    private function syncFileBackedTemplates(): bool
    {
        $extensionService = $this->di['mod_service']('extension');
        $templatesByCode = [];
        foreach ($this->getTemplateRepository()->findAll() as $template) {
            $templatesByCode[$template->getActionCode()] = $template;
        }

        $finder = new Finder();
        $finder = $finder->files()->in(PATH_MODS . '/*/templates/email/')->name('*.html.twig');

        foreach ($finder as $file) {
            $code = $file->getBasename('.html.twig');
            $module = strtolower(Path::getFilenameWithoutExtension(Path::getDirectory(Path::getDirectory($file->getPath()))));

            // Skip if module is not active.
            if (!$extensionService->isExtensionActive('mod', $module)) {
                continue;
            }

            $template = $templatesByCode[$code] ?? null;
            $default = $this->getDefaultTemplate($code, ['code' => $code]);
            if ($default === null) {
                continue;
            }

            if (!$template instanceof EmailTemplate) {
                $this->createBuiltinTemplateRecord($code, $default);

                continue;
            }

            if (!$this->isCustomTemplate($template)) {
                $this->syncBuiltinTemplate($template, $default);
            }
        }

        $this->di['logger']->info('Synced file-backed email templates for installed modules.');

        return true;
    }

    public function templateBatchDisable(): bool
    {
        $this->templateBatchGenerate();
        $this->getTemplateRepository()->setAllEnabled(false);
        $this->di['logger']->info('Disabled all email templates');

        return true;
    }

    public function templateBatchEnable(): bool
    {
        $this->templateBatchGenerate();
        $this->getTemplateRepository()->setAllEnabled(true);
        $this->di['logger']->info('Enabled all email templates');

        return true;
    }

    public function getTemplate(int $id): EmailTemplate
    {
        $template = $this->getTemplateRepository()->find($id);
        if (!$template instanceof EmailTemplate) {
            throw new \ClientFence\Exception('Email template not found');
        }

        if (!$this->isCustomTemplate($template)) {
            $default = $this->getDefaultTemplate($template->getActionCode());
            if ($default !== null) {
                $this->syncBuiltinTemplate($template, $default);
            }
        }

        return $template;
    }

    public function getTemplateList(array $data = []): array
    {
        $qb = $this->getTemplateRepository()->getSearchQueryBuilder($data);

        $result = $this->di['pager']->paginateDoctrineQuery($qb, PaginationOptions::fromArray($data));

        $list = [];
        foreach ($result['list'] as $templateRow) {
            if ($templateRow instanceof EmailTemplate) {
                $templateRow = $templateRow->toApiArray();
            }

            if (!is_array($templateRow)) {
                continue;
            }

            $list[] = $this->templateRowToApiArray($templateRow);
        }
        $result['list'] = $list;

        return $result;
    }

    public function getBrokenTemplateCount(): int
    {
        return $this->getTemplateRepository()->countBroken();
    }

    public function validateAllTemplates(): array
    {
        $templates = $this->getTemplateRepository()->findAll();
        $results = ['valid' => 0, 'invalid' => 0, 'errors' => []];
        $systemService = $this->di['mod_service']('System');

        foreach ($templates as $template) {
            $error = null;
            $versionLang = null;

            try {
                [$subjectTemplate, $contentTemplate] = $this->getEffectiveTemplateParts($template);
                $vars = $this->getVars($template);
                $systemService->renderEmailTplString($contentTemplate, $vars);
                $systemService->renderEmailTplString($subjectTemplate, $vars);
                // ClientFence core patch: the template's language versions are checked too, each in its language.
                foreach (Translations::forTemplate($this->di, (int) $template->getId()) as $versionLang => $version) {
                    $systemService->renderEmailTplString($version['content'], $vars, null, $versionLang);
                    $systemService->renderEmailTplString($version['subject'], $vars, null, $versionLang);
                }
                $versionLang = null;
            } catch (\Throwable $e) {
                $error = ($versionLang !== null ? $versionLang . ': ' : '') . $e->getMessage();
            }

            if ($error !== null) {
                $template->setLastError($error);
                $template->setErrorCheckedAt(new \DateTimeImmutable());
                $this->di['logger']->warning(sprintf('Email template validation failed for "%s": %s', $template->getActionCode(), $error));
                ++$results['invalid'];
                $results['errors'][] = [
                    'id' => $template->getId(),
                    'action_code' => $template->getActionCode(),
                    'error' => $error,
                ];
            } else {
                if ($template->hasError()) {
                    $template->clearError();
                }
                ++$results['valid'];
            }
        }

        $this->di['em']->flush();

        return $results;
    }

    /**
     * ClientFence core patch: staff move one queued email whose site cannot serve now to the main site
     * (ClientFence\Site::moveToPrimary()). Only an email still to be built moves (owner 2026-12-01): it is built there
     * with the main site's sender; a built one would keep its own site's sender.
     */
    public function moveQueuedToPrimary(int $id, \Model_Admin $staff): bool
    {
        if ($this->di['dbal']->fetchOne('SELECT status FROM email_queue WHERE id = ?', [$id]) !== QueuedEmail::STATUS_TEMPLATE_WAIT) {
            throw new \ClientFence\InformationException('Only an email that is still waiting to be built can be moved to the main site.');
        }
        \ClientFence\Site::moveToPrimary($this->di, 'email_queue', $id, $staff);
        // Due at the next cron run: findDueBatch() takes a waiting email only after the stale time.
        $this->di['dbal']->update('email_queue', ['updated_at' => date('Y-m-d H:i:s', time() - (QueuedEmailRepository::SENDING_STALE_MINUTES + 1) * 60)], ['id' => $id]);

        return true;
    }

    /**
     * Sends emails from queue, respecting the configured time limit and emails per cron limit.
     * If an email fails to be sent, it will be skipped and retried on the next cron run until the retry limit is reached.
     */
    public function batchSend(): void
    {
        $mod = $this->di['mod']('email');
        $settings = $mod->getConfig();

        $time_limit = ($settings['time_limit'] ?? 5) * 60;
        $sendPerCron = $settings['queue_once'] ?? 0;

        $start = time();

        // ClientFence core patch (CF-943): one email in memory at a time; thousands of waiting ones at once ended the whole cron run.
        foreach ($this->getQueuedEmailRepository()->findDueBatch((int) $sendPerCron) as $id) {
            $email = $this->getQueuedEmailRepository()->find($id);
            if (!$email instanceof QueuedEmail) {
                continue;
            }
            $this->_sendFromQueue($email);
            $this->di['em']->detach($email);
            if ($time_limit && time() - $start > $time_limit) {
                break;
            }
        }
    }

    /**
     * @return array{content: string, name: string, mime: string}|null
     */
    private function queuedAttachmentToArray(QueuedEmail $queue): ?array
    {
        $content = $queue->getAttachmentContent();
        if ($content === null) {
            return null;
        }

        return [
            'content' => $content,
            'name' => $queue->getAttachmentName() ?? 'attachment',
            'mime' => $queue->getAttachmentMime() ?? 'application/octet-stream',
        ];
    }

    /**
     * @return string[]
     */
    private function parseBccAddresses(string $value): array
    {
        $addresses = [];
        foreach (explode(',', $value) as $address) {
            $address = trim($address);
            if ($address === '') {
                continue;
            }

            if (filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $addresses[] = $address;
            } else {
                $this->di['logger']->setChannel('email')->warning('Skipping invalid Bcc address: ' . $address);
            }
        }

        return $addresses;
    }

    /**
     * ClientFence core patch (CF-914): the log copy of a queued email. A copy that cannot be saved is only reported: the
     * email already went out, or is given up on, and would be sent again at every cron run.
     *
     * @param array{content: string, name: string, mime: string}|null $attachment
     */
    private function logCopy(QueuedEmail $queue, ?array $attachment, ?string $site): void
    {
        try {
            $this->di['mod_service']('activity')->logEmail($queue->getSubject(), $queue->getClientId(), $queue->getSender(), $queue->getRecipient(), $queue->getContent(), null, $attachment, $site);
        } catch (\Throwable $e) {
            $this->di['logger']->setChannel('email')->error('The log copy of an email could not be saved: ' . $e->getMessage());
        }
    }

    private function _sendFromQueue(QueuedEmail $queue, bool $throw_exceptions = false, bool $sensitive = false): bool
    {
        $extensionService = $this->di['mod_service']('extension');
        if ($extensionService->isExtensionActive('mod', 'demo')) {
            return false;
        }
        $stale = new \DateTime('-' . QueuedEmailRepository::SENDING_STALE_MINUTES . ' minutes');
        if ($queue->getStatus() === QueuedEmail::STATUS_TEMPLATE_WAIT) {
            $em = $this->di['em'];
            $db = $em->getConnection();
            // Claim the template and replace it with its rendered emails in one transaction.
            try {
                return $db->transactional(function () use ($db, $em, $queue, $stale): bool {
                    $claimed = $db->executeStatement(
                        'UPDATE email_queue SET updated_at = ? WHERE id = ? AND status = ? AND updated_at < ?',
                        [date('Y-m-d H:i:s'), $queue->getId(), QueuedEmail::STATUS_TEMPLATE_WAIT, $stale->format('Y-m-d H:i:s')],
                    );
                    if ($claimed === 0) {
                        return false;
                    }
                    $site = SiteMail::deliverySite($this->di, (int) $queue->getId());
                    $data = json_decode((string) $this->di['crypt']->decrypt($queue->getContent()), true, flags: JSON_THROW_ON_ERROR);
                    $data['attachment'] = $this->queuedAttachmentToArray($queue);
                    \ClientFence\Site::within($this->di, $site, fn () => $this->sendTemplateOnSite($data, deferred: true));
                    $em->remove($queue);
                    $em->flush();

                    return true;
                });
            } catch (\Throwable $e) {
                $db->update('email_queue', ['updated_at' => date('Y-m-d H:i:s')], ['id' => $queue->getId(), 'status' => QueuedEmail::STATUS_TEMPLATE_WAIT]);
                $this->di['logger']->setChannel('email')->error($e->getMessage());

                return false;
            }
        }
        if (!$sensitive) {
            // ClientFence core patch: shutdown and cron must not send the same queued email.
            $claimed = $this->di['em']->getConnection()->executeStatement(
                "UPDATE email_queue SET status = 'sending', updated_at = ? WHERE id = ? AND (status IN (?, ?, ?) OR (status IN ('sending', ?) AND updated_at < ?))",
                [date('Y-m-d H:i:s'), $queue->getId(), QueuedEmail::STATUS_UNSENT, QueuedEmail::STATUS_PENDING, QueuedEmail::STATUS_FAILED, QueuedEmail::STATUS_SITE_WAIT, $stale->format('Y-m-d H:i:s')]
            );
            if ($claimed === 0) {
                return false;
            }
        }
        // ClientFence core patch: a retry of an email cut off while 'sending' (findDueBatch) counts as a try.
        if ($queue->getStatus() === 'sending') {
            $queue->setTries($queue->getTries() + 1);
        }
        $queue->setStatus('sending');
        $this->di['em']->flush();

        $queue->setContent($queue->getContent() . PHP_EOL);

        $mod = $this->di['mod']('email');
        $settings = $mod->getConfig();
        $log = !$sensitive && isset($settings['log_enabled']) && $settings['log_enabled'];

        $sender = [
            'email' => $queue->getSender(),
            'name' => $queue->getFromName(),
        ];
        $recipient = [
            'email' => $queue->getRecipient(),
            'name' => $queue->getToName(),
        ];

        $attachment = $this->queuedAttachmentToArray($queue);
        // ClientFence core patch: the email log keeps the site the email was built on (ClientFence\Site::recordScope()).
        $site = null;
        try {
            // ClientFence core patch: the transport of the site the email was queued for (SiteMail), else the Email settings'.
            $queueId = $sensitive ? null : (int) $queue->getId();
            $deliverySite = SiteMail::deliverySite($this->di, $queueId);
            $delivery = SiteMail::transport($this->di, $queueId, $settings, $deliverySite);
            $site = $log ? ($this->di['dbal']->fetchOne('SELECT site FROM email_queue WHERE id = ?', [(int) $queue->getId()]) ?: null) : null;
            // ClientFence core patch: resolve mailHeaders for the same site as the transport.
            $headers = SiteMail::headers($this->di, $deliverySite);
            $mail = new \ClientFence\Mail($sender, $recipient, $queue->getSubject(), $queue->getContent(), $delivery['mailer'] ?? 'sendmail', $delivery['custom_dsn'] ?? null);

            if ($attachment !== null) {
                $mail->attach($attachment['content'], $attachment['name'], $attachment['mime']);
            }

            // ClientFence core patch: a Reply-To kept for this email (ReplyTo.php) wins over the setting.
            $replyTo = ReplyTo::find($this->di, (int) $queue->getId()) ?? (array_key_exists('reply_to', $headers) ? $headers['reply_to'] : ($settings['reply_to'] ?? null));
            if (!empty($replyTo)) {
                if (filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
                    $mail->addReplyTo($replyTo);
                } else {
                    $this->di['logger']->setChannel('email')->warning('Skipping invalid Reply-To address: ' . $replyTo);
                }
            }

            // ClientFence core patch: List-Unsubscribe headers of a marketing email (Client/Privacy.php).
            $unsubscribe = \ClientFence\Mod\Client\Privacy::queuedUnsubscribe($this->di, (int) $queue->getId());
            if ($unsubscribe !== null) {
                $mail->addListUnsubscribe($unsubscribe);
            }

            // ClientFence core patch: sign-in links must never be copied to the configured Bcc recipients.
            if (!$sensitive) {
                $bccAddresses = $headers['bcc'] ?? (!empty($settings['bcc_email'])
                    ? ($this->validatedBccAddresses[$deliverySite->key ?? ''] ??= $this->parseBccAddresses((string) $settings['bcc_email']))
                    : []);
                if ($bccAddresses !== []) {
                    $mail->addBcc($bccAddresses);
                }
            }

            if (!Environment::isProduction()) {
                $this->di['logger']->setChannel('email')->info('Skip email sending. Application ENV: ' . Environment::getCurrentEnvironment());

                return true;
            }

            $mail->send($delivery);

            // It sent without causing an exception (error), so we are safe to log it now
            if ($log) {
                $this->logCopy($queue, $attachment, $site);
            }

            try {
                $queueId = (int) $queue->getId();
                $this->di['em']->remove($queue);
                $this->di['em']->flush();
                ReplyTo::forget($this->di, $queueId);
                \ClientFence\Mod\Client\Privacy::forgetUnsubscribe($this->di, $queueId);
            } catch (\Exception $e) {
                $this->di['logger']->setChannel('email')->error($e->getMessage());
            }
        } catch (\ClientFence\SiteUnavailableException $e) {
            // ClientFence core patch: defer unavailable sites without consuming a send attempt.
            $queue->setStatus(QueuedEmail::STATUS_SITE_WAIT);
            $this->di['em']->flush();
            $this->di['logger']->setChannel('email')->error($e->getMessage());
            if ($throw_exceptions) {
                throw $e;
            }

            return false;
        } catch (\Throwable $e) { // ClientFence core patch: an \Error too, or the email stays 'sending' and the batch stops.
            $message = $e->getMessage();
            $this->di['logger']->setChannel('email')->error($e->getMessage());

            if ($queue->getPriority()) {
                $queue->setPriority($queue->getPriority() - 1);
            }

            $queue->setStatus(QueuedEmail::STATUS_FAILED);
            $queue->setTries($queue->getTries() + 1);
            $this->di['em']->flush();

            $maxTries = $settings['cancel_after'] ?? 5;
            // ClientFence core patch: given up on only after 3 days too. With the mail server down for half an hour
            // (6 cron runs) every queued email was deleted, and with the email log off (the default) for good.
            $created = $queue->getCreatedAt();
            if ($queue->getTries() > $maxTries && ($created === null || $created->getTimestamp() < time() - 3 * 86400)) {
                // The email failed to send after the max number of tries. This might be because of a server error, so let's be sure to log it which gives the client the ability to resend it.
                if ($log) {
                    $this->logCopy($queue, $attachment, $site);
                }
                $goneId = $queue->getId();
                $this->di['em']->remove($queue);
                $this->di['em']->flush();
                try {
                    // ClientFence core patch (CF-739): a mailing's report counts an email gone from the queue as sent. No class of that module: it can be uninstalled.
                    $this->di['em']->getConnection()->update('mod_massmailer_recipient', ['status' => 'failed'], ['queue_id' => $goneId]);
                } catch (\Doctrine\DBAL\Exception $error) {
                    $this->di['logger']->setChannel('email')->error($error->getMessage());
                }
                // ClientFence core patch: one bell notification a day while emails are given up on.
                \ClientFence\Mod\Clientfence\Notifications::staff($this->di, 'email_failed', [], 'extension/settings/email#tab-email', 'email', null, 'email_failed:' . date('Y-m-d'));
            }

            if ($throw_exceptions) {
                // If the error message is long, truncate it and inform the user the rest is in the error log.
                $truncated = (strlen($message) > 350) ? __trans('Error message truncated due to length, please check the error log for the complete message: ') . substr($message, 0, 350) . '...' : $message;

                throw new \ClientFence\Exception($truncated);
            }
        }

        return true;
    }
}
