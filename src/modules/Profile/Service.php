<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Profile;

use ClientFence\Mod\Client\Entity\Client;
use ClientFence\Mod\Client\Entity\ClientPasswordReset;
use ClientFence\Mod\Staff\Entity\Admin;
use ClientFence\Mod\Staff\Entity\AdminPasswordReset;
use ClientFence\i18n;
use ClientFence\InformationException;
use ClientFence\InjectionAwareInterface;
use ClientFence\Tools;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Locales;

class Service implements InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function getModulePermissions(): array
    {
        return [
            'can_always_access' => true,
            'hide_permissions' => true,
        ];
    }

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function changeAdminPassword(Admin $admin, $new_password): bool
    {
        $event_params = ['id' => $admin->getId()];
        $this->di['events_manager']->fire(['event' => 'onBeforeAdminStaffProfilePasswordChange', 'params' => $event_params]);

        $this->di['em']->getRepository(AdminPasswordReset::class)
            ->changePassword($admin, $this->di['password']->hashIt($new_password));

        $event_params = [];
        $event_params['id'] = $admin->getId();
        $this->di['events_manager']->fire(['event' => 'onAfterAdminStaffProfilePasswordChange', 'params' => $event_params]);

        $this->di['logger']->info('Changed profile password');

        return true;
    }

    public function generateNewApiKey(Admin $admin): bool
    {
        $event_params = [];
        $event_params['id'] = $admin->getId();
        $this->di['events_manager']->fire(['event' => 'onBeforeAdminStaffApiKeyChange', 'params' => $event_params]);

        $admin->setApiToken($this->di['tools']->generatePassword(32));
        $this->di['em']->persist($admin);
        $this->di['em']->flush();

        $this->invalidateSessions('admin', (int) $admin->getId());

        $this->di['events_manager']->fire(['event' => 'onAfterAdminStaffApiKeyChange', 'params' => $event_params]);

        $this->di['logger']->info('Generated new API key');

        return true;
    }

    public function updateAdmin(Admin $admin, array $data): bool
    {
        $event_params = $data;
        $event_params['id'] = $admin->getId();
        $this->di['events_manager']->fire(['event' => 'onBeforeAdminStaffProfileUpdate', 'params' => $event_params]);

        $oldEmail = $admin->getEmail();
        $admin->setEmail($data['email'] ?? $oldEmail);
        $admin->setName($data['name'] ?? $admin->getName());
        $admin->setSignature($data['signature'] ?? $admin->getSignature());
        if (array_key_exists('timezone', $data)) {
            $admin->setTimezone(i18n::validateTimezone($data['timezone']));
        }
        $this->di['em']->persist($admin);
        $this->di['em']->flush();

        // ClientFence core patch: reset links sent to a previous sign-in email must stop working.
        if ($admin->getEmail() !== $oldEmail) {
            $this->di['em']->getRepository(AdminPasswordReset::class)->deleteResetsForAdmin((int) $admin->getId());
        }

        // ClientFence core patch: staff can switch their own ticket notifications on or off.
        if (array_key_exists('ticket_emails', $data)) {
            \ClientFence\Mod\Support\TicketEmails::saveEmailsOn($this->di, (int) $admin->getId(), (bool) $data['ticket_emails']);
        }

        $event_params = [];
        $event_params['id'] = $admin->getId();
        $this->di['events_manager']->fire(['event' => 'onAfterAdminStaffProfileUpdate', 'params' => $event_params]);

        $this->di['logger']->info('Updated profile');

        return true;
    }

    public function getAdminIdentityArray(Admin $identity): array
    {
        return [
            'id' => $identity->getId(),
            'email' => $identity->getEmail(),
            'name' => $identity->getName(),
            'signature' => $identity->getSignature(),
            'status' => $identity->getStatus(),
            'api_token' => $identity->getApiToken(),
            'timezone' => $identity->getTimezone(),
            // ClientFence core patch: show the ticket email preference on the staff profile.
            'ticket_emails' => \ClientFence\Mod\Support\TicketEmails::emailsOn($this->di, (int) $identity->getId()),
            'created_at' => $identity->getCreatedAt()?->format('Y-m-d'),
            'updated_at' => $identity->getUpdatedAt()?->format('Y-m-d'),
        ];
    }

    public function updateClient(Client $client, array $data = []): bool
    {
        // ClientFence core patch (0.8.9 port): confirmation cannot approve an address while it is being replaced.
        return $this->di['dbal']->transactional(function () use ($client, $data): bool {
            $this->di['dbal']->executeStatement('UPDATE client SET email_approved = email_approved WHERE id = ?', [$client->getId()]);

            return $this->updateClientProfile($client, $data);
        });
    }

    private function updateClientProfile(Client $client, array $data): bool
    {
        $event_params = $data;
        $event_params['id'] = $client->getId();
        $this->di['events_manager']->fire(['event' => 'onBeforeClientProfileUpdate', 'params' => $event_params]);

        $mod = $this->di['mod']('client');
        $config = $mod->getConfig();
        // ClientFence core patch: the client sets only the custom fields it sees, each answer checked; a blank password field keeps the saved one (Client/CustomFields.php).
        $data = \ClientFence\Mod\Client\CustomFields::input($config, $data, \ClientFence\Mod\Client\CustomFields::CLIENT, \ClientFence\Mod\Client\CustomFields::values($client), false, $this->di);
        $email = $data['email'] ?? '';
        // ClientFence core patch: an update without an email (the language menu sends only `lang`) changes no email.
        if (
            $email !== ''
            && $client->getEmail() != $email
            && isset($config['disable_change_email'])
            && $config['disable_change_email']
        ) {
            throw new InformationException('Email address cannot be changed');
        }

        if (!empty($email)) {
            $this->di['tools']->validateAndSanitizeEmail($data['email']);

            $clientService = $this->di['mod_service']('client');
            if ($clientService->emailAlreadyRegistered($email, $client)) {
                throw new InformationException('This email address is already registered.');
            }

            if ($client->getEmail() !== $email) {
                $this->di['dbal']->executeStatement('UPDATE client SET email_approved = 0 WHERE id = ?', [$client->getId()]);
                $clientService->revokeEmailConfirmations((int) $client->getId());
                $this->di['em']->getRepository(ClientPasswordReset::class)->deleteResetsForClient((int) $client->getId());
                $client->setEmail($email);
                $client->setEmailApproved(false);

                $clientConfig = $this->di['mod_config']('client');
                if (isset($clientConfig['require_email_confirmation']) && $clientConfig['require_email_confirmation']) {
                    $clientService = $this->di['mod_service']('client');
                    $clientService->sendEmailConfirmationForClient($client);
                }
            }
        }

        if (isset($data['phone_cc']) && $data['phone_cc'] !== '') {
            $client->setPhoneCc((string) Tools::validatePhoneCC($data['phone_cc']));
        }

        if (isset($data['phone']) && is_string($data['phone']) && $data['phone'] !== '') {
            $client->setPhone(Tools::validatePhoneNumber($data['phone']));
        }

        $client->setFirstName($data['first_name'] ?? $client->getFirstName());
        if (array_key_exists('billing_email', $data)) {
            $client->setBillingEmail($data['billing_email']);
        }
        $client->setLastName($data['last_name'] ?? $client->getLastName());
        // ClientFence core patch (CF-254): Birthday and Gender hidden in Clients > Settings keep their stored values, unchecked
        // (the client cannot correct a hidden one).
        if (!\ClientFence\Mod\Client\Service::hidesBirthdayGender($this->di)) {
            $client->setGender(ClientValidator::validateGender($data['gender'] ?? $client->getGender()));
            $birthday = ClientValidator::validateBirthday($data['birthday'] ?? $client->getBirthday()?->format('Y-m-d'));
            $client->setBirthday($birthday !== null ? new \DateTime($birthday) : null);
        }
        $client->setCompany($data['company'] ?? $client->getCompany());
        $oldVat = $client->getCompanyVat();
        $oldCountry = $client->getCountry();
        $client->setCompanyVat($data['company_vat'] ?? $client->getCompanyVat());
        $client->setCompanyNumber($data['company_number'] ?? $client->getCompanyNumber());
        // ClientFence core patch (GitHub #31): the client sets the purchase order number their new invoices start with.
        if (array_key_exists('po_number', $data)) {
            $client->setPoNumber(\ClientFence\Mod\Invoice\Service::poNumber($data['po_number']));
        }
        $client->setType($data['type'] ?? $client->getType());
        $client->setAddress1($data['address_1'] ?? $client->getAddress1());
        $client->setAddress2($data['address_2'] ?? $client->getAddress2());
        $country = $data['country'] ?? $client->getCountry();
        if (!empty($country) && !Countries::exists($country)) {
            throw new InformationException('Invalid country code: :code', [':code' => $country]);
        }
        $client->setCountry($country);
        $client->setPostcode($data['postcode'] ?? $client->getPostcode());
        $client->setCity($data['city'] ?? $client->getCity());
        $client->setState($data['state'] ?? $client->getState());
        $lang = $data['lang'] ?? $client->getLang();
        if (!empty($lang) && !Locales::exists($lang)) {
            throw new InformationException('Invalid locale code: :code', [':code' => $lang]);
        }
        $client->setLang($lang);
        if (array_key_exists('timezone', $data)) {
            $client->setTimezone(i18n::validateTimezone($data['timezone']));
        }
        $client->setNotes($data['notes'] ?? $client->getNotes());
        $client->setCustom1($data['custom_1'] ?? $client->getCustom1());
        $client->setCustom2($data['custom_2'] ?? $client->getCustom2());
        $client->setCustom3($data['custom_3'] ?? $client->getCustom3());
        $client->setCustom4($data['custom_4'] ?? $client->getCustom4());
        $client->setCustom5($data['custom_5'] ?? $client->getCustom5());
        $client->setCustom6($data['custom_6'] ?? $client->getCustom6());
        $client->setCustom7($data['custom_7'] ?? $client->getCustom7());
        $client->setCustom8($data['custom_8'] ?? $client->getCustom8());
        $client->setCustom9($data['custom_9'] ?? $client->getCustom9());
        $client->setCustom10($data['custom_10'] ?? $client->getCustom10());
        $client->setCustom11($data['custom_11'] ?? $client->getCustom11());
        $client->setCustom12($data['custom_12'] ?? $client->getCustom12());
        $client->setCustom13($data['custom_13'] ?? $client->getCustom13());
        $client->setCustom14($data['custom_14'] ?? $client->getCustom14());
        $client->setCustom15($data['custom_15'] ?? $client->getCustom15());
        $client->setCustom16($data['custom_16'] ?? $client->getCustom16());
        $client->setCustom17($data['custom_17'] ?? $client->getCustom17());
        $client->setCustom18($data['custom_18'] ?? $client->getCustom18());
        $client->setCustom19($data['custom_19'] ?? $client->getCustom19());
        $client->setCustom20($data['custom_20'] ?? $client->getCustom20());
        // ClientFence core patch: EU VAT numbers are checked with VIES and set the tax exemption (Invoice/EuVat.php).
        \ClientFence\Mod\Invoice\EuVat::apply($this->di, $client, $oldVat, $oldCountry, array_key_exists('company_vat', $data));

        $this->di['em']->persist($client);
        $this->di['em']->flush();

        $this->di['events_manager']->fire(['event' => 'onAfterClientProfileUpdate', 'params' => ['id' => $client->getId()]]);

        $this->di['logger']->info('Updated profile');

        return true;
    }

    public function resetApiKey(Client $client): ?string
    {
        $client->setApiToken($this->di['tools']->generatePassword(32));

        $this->di['em']->persist($client);
        $this->di['em']->flush();

        $this->invalidateSessions('client', (int) $client->getId());

        $this->di['logger']->info('Generated new API key');

        return $client->getApiToken();
    }

    public function changeClientPassword(Client $client, $new_password): bool
    {
        $event_params = ['id' => $client->getId()];
        $this->di['events_manager']->fire(['event' => 'onBeforeClientProfilePasswordChange', 'params' => $event_params]);

        $this->di['em']->getRepository(ClientPasswordReset::class)->changePassword($client, $this->di['password']->hashIt($new_password));

        $this->di['events_manager']->fire(['event' => 'onAfterClientProfilePasswordChange', 'params' => ['id' => $client->getId()]]);

        $this->di['logger']->info('Changed profile password');

        return true;
    }

    public function logoutClient(): bool
    {
        $this->di['session']->destroy('client');
        $this->di['logger']->info('Logged out');

        return true;
    }

    public function invalidateSessions(?string $type = null, ?int $id = null): bool
    {
        if (empty($type)) {
            $auth = new \ClientFence\Authorization($this->di);
            if ($auth->isAdminLoggedIn()) {
                $type = 'admin';
            } elseif ($auth->isClientLoggedIn()) {
                $type = 'client';
            } else {
                throw new \ClientFence\Exception('Unable to invalidate sessions, nobody is logged in');
            }
        }

        if (empty($id)) {
            switch ($type) {
                case 'admin':
                    $admin = $this->di['session']->get('admin');
                    $id = (int) $admin['id'];

                    break;
                case 'client':
                    $id = (int) $this->di['session']->get('client_id');

                    break;
            }
        }

        if ($type !== 'admin' && $type !== 'client') {
            throw new \ClientFence\Exception('Unable to invalidate sessions, an invalid type was used');
        }

        // ClientFence core patch: a client's own sign-in also ends where it acts in other accounts (Client\Users proxy user, CF-474).
        if ($type === 'client') {
            $this->di['em']->getConnection()->executeStatement('UPDATE client_user SET session_version = session_version + 1 WHERE own_client_id = ?', [$id]);
        }

        $sessions = $this->getSessions();
        foreach ($sessions as $session) {
            // ClientFence core patch (QA r6 A-01): the session making the change stays signed in. Its row used to be
            // written back at the end of the request; PdoSessionHandler no longer brings a deleted row back.
            if (session_id() !== '' && $session['id'] === session_id()) {
                continue;
            }
            $this->deleteSessionIfMatching($session, $type, $id);
        }

        return true;
    }

    private function getSessions(): array
    {
        $query = 'SELECT * FROM session WHERE content IS NOT NULL AND content <> ""';

        return $this->di['em']->getConnection()->fetchAllAssociative($query);
    }

    private function deleteSessionIfMatching(array $session, string $type, int $id): void
    {
        $data = base64_decode((string) $session['content'], true);
        if ($data === false) {
            return;
        }

        $sessionData = $this->decodeSessionData($data);
        if (!is_array($sessionData)) {
            return;
        }

        if ($type === 'admin') {
            $admin = $sessionData['admin'] ?? null;
            if (is_array($admin) && isset($admin['id']) && (int) $admin['id'] === $id) {
                $this->trashSessionByArray($session);
            }
        } else {
            $clientId = $sessionData['client_id'] ?? null;
            if (is_int($clientId) && $clientId === $id) {
                $this->trashSessionByArray($session);
            }
        }
    }

    // Decodes raw PHP session serialization. Order-independent, unlike matching
    // the serialized string, and usable without an active session (unlike
    // session_decode), so this also works from CLI/cron. Null means malformed:
    // callers treat that as "no match" and leave the row alone.
    /**
     * ClientFence core patch: who a stored session (its base64 `content`) is signed in as, for the sign-in history's
     * "Active" mark (Clientfence/SignInHistory.php).
     *
     * @return array{admin_id: ?int, client_id: ?int, user_id: ?int}
     */
    public function sessionLogin(string $content): array
    {
        $data = base64_decode($content, true);
        $values = $data === false ? null : $this->decodeSessionData($data);
        $admin = $values['admin'] ?? null;

        $user = $values['clientfence_user'] ?? null;

        return ['admin_id' => is_array($admin) && isset($admin['id']) ? (int) $admin['id'] : null, 'client_id' => is_int($values['client_id'] ?? null) ? $values['client_id'] : null, 'user_id' => is_array($user) && isset($user['user_id']) ? (int) $user['user_id'] : null];
    }

    private function decodeSessionData(string $data): ?array
    {
        $result = [];
        $references = [];
        $offset = 0;
        $length = strlen($data);

        while ($offset < $length) {
            $separator = strpos($data, '|', $offset);
            if ($separator === false) {
                return null;
            }

            $key = substr($data, $offset, $separator - $offset);
            if ($key === '') {
                return null;
            }

            $parsed = $this->parseSessionValue($data, $separator + 1, $references);
            if ($parsed === null) {
                return null;
            }

            [$value, $offset] = $parsed;
            $result[$key] = $value;
        }

        return $result;
    }

    // Parses one serialized value at the given offset. Returns the value and the
    // offset of the first unconsumed byte, or null when malformed.
    private function parseSessionValue(string $data, int $offset, array &$references): ?array
    {
        $type = $data[$offset] ?? null;

        switch ($type) {
            case 'N':
                if (($data[$offset + 1] ?? '') !== ';') {
                    return null;
                }

                return [null, $offset + 2];

            case 'b':
            case 'i':
            case 'd':
                $end = strpos($data, ';', $offset);
                if ($end === false) {
                    return null;
                }
                $raw = substr($data, $offset + 2, $end - $offset - 2);
                if ($type === 'b' && $raw !== '0' && $raw !== '1') {
                    return null;
                }
                if (($type === 'i' || $type === 'd') && !is_numeric($raw)) {
                    return null;
                }
                $value = match ($type) {
                    'b' => $raw === '1',
                    'i' => (int) $raw,
                    default => (float) $raw,
                };

                return [$value, $end + 1];

            case 's':
                if (($data[$offset + 1] ?? '') !== ':') {
                    return null;
                }
                $quote = strpos($data, ':"', $offset);
                if ($quote === false) {
                    return null;
                }
                $stringLength = substr($data, $offset + 2, $quote - $offset - 2);
                if (!ctype_digit($stringLength)) {
                    return null;
                }
                $stringLength = (int) $stringLength;
                $value = substr($data, $quote + 2, $stringLength);
                if (strlen($value) !== $stringLength || substr($data, $quote + 2 + $stringLength, 2) !== '";') {
                    return null;
                }
                $references[] = $value;

                return [$value, $quote + 2 + $stringLength + 2];

            case 'a':
            case 'O':
                $headerEnd = strpos($data, ':{', $offset);
                if ($headerEnd === false) {
                    return null;
                }
                if ($type === 'O') {
                    $classStart = strpos($data, ':"', $offset);
                    if ($classStart === false || $classStart > $headerEnd) {
                        return null;
                    }
                }
                // The entry count sits between the last colon before the header
                // end and the header end itself, for both a:N:{ and O:N:"C":M:{.
                $colon = strrpos(substr($data, $offset, $headerEnd - $offset), ':');
                if ($colon === false) {
                    return null;
                }
                $count = substr($data, $offset + $colon + 1, $headerEnd - $offset - $colon - 1);
                if (!ctype_digit($count)) {
                    return null;
                }
                $count = (int) $count;
                $values = [];
                $references[] = null;
                $referenceIndex = count($references) - 1;
                $position = $headerEnd + 2;
                for ($i = 0; $i < $count; ++$i) {
                    $parsedKey = $this->parseSessionValue($data, $position, $references);
                    if ($parsedKey === null) {
                        return null;
                    }
                    $parsedValue = $this->parseSessionValue($data, $parsedKey[1], $references);
                    if ($parsedValue === null) {
                        return null;
                    }
                    if (is_array($parsedKey[0])) {
                        return null;
                    }
                    $values[$parsedKey[0]] = $parsedValue[0];
                    $position = $parsedValue[1];
                }
                if (($data[$position] ?? '') !== '}') {
                    return null;
                }
                $references[$referenceIndex] = $values;

                return [$values, $position + 1];

            case 'r':
            case 'R':
                $end = strpos($data, ';', $offset);
                if ($end === false) {
                    return null;
                }
                $index = substr($data, $offset + 2, $end - $offset - 2);
                if (!ctype_digit($index) || !isset($references[(int) $index - 1])) {
                    return null;
                }

                return [$references[(int) $index - 1], $end + 1];

            default:
                return null;
        }
    }

    private function trashSessionByArray(array $session): void
    {
        $this->di['em']->getConnection()->executeStatement('DELETE FROM session WHERE id = :id', ['id' => $session['id']]);
    }
}
