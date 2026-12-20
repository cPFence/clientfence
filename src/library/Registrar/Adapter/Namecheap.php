<?php

declare(strict_types=1);
use GeoIp2\Model\Domain;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

class Registrar_Adapter_Namecheap extends Registrar_AdapterAbstract implements Registrar_TldPrices, Registrar_TransferStatus
{
    public $config = [
        'api-user-id' => null,
        'api-key' => null,
        'username' => null,
        'ip' => null,
    ];

    public function isKeyValueNotEmpty($array, $key): bool
    {
        $value = $array[$key] ?? '';
        if (strlen(trim($value)) == 0) {
            return false;
        }

        return true;
    }

    public function __construct($options)
    {
        if (!empty($options['api-key'])) {
            $this->config['api-key'] = $options['api-key'];
        } else {
            throw new Registrar_Exception(':domain_registrar is not fully configured. Please configure the :missing', [':domain_registrar' => 'Namecheap', ':missing' => 'API Key'], 3001);
        }

        if (!empty($options['username'])) {
            $this->config['username'] = $options['username'];
        } else {
            throw new Registrar_Exception(':domain_registrar is not fully configured. Please configure the :missing', [':domain_registrar' => 'Namecheap', ':missing' => 'Username'], 3001);
        }

        if (empty($options['api-user-id'])) {
            $this->config['api-user-id'] = $options['username'];
        } else {
            $this->config['api-user-id'] = $options['api-user-id'];
        }

        if (!empty($options['ip'])) {
            $this->config['ip'] = $options['ip'];
        } else {
            throw new Registrar_Exception(':domain_registrar is not fully configured. Please configure the :missing', [':domain_registrar' => 'Namecheap', ':missing' => 'server IP address'], 3001);
        }
    }

    public static function getUnsupportedActions(): array
    {
        return ['getEpp'];
    }

    public static function getConfig(): array
    {
        return [
            'label' => __trans('Manages domains on Namecheap via API. Namecheap requires your server IP in order to work.'),
            'form' => [
                'api-user-id' => [
                    'text', [
                        'label' => __trans('Reseller ID'),
                        'description' => __trans('Namecheap Reseller ID. If you don\'t have one, leave this blank.'),
                        'required' => false,
                    ],
                ],
                'api-key' => [
                    'password', [
                        'label' => __trans('API Key'),
                        'description' => __trans('You can get this at Namecheap control panel.'),
                        'required' => true,
                        'secret' => true,
                    ],
                ],
                'username' => [
                    'text', [
                        'label' => __trans('Namecheap Username'),
                        'description' => __trans('The username you use to login to the Namecheap control panel.'),
                        'required' => true,
                    ],
                ],
                'ip' => [
                    'text', [
                        'label' => __trans('Server\'s Public IP Address'),
                        'description' => __trans('Public IP address of this server. Ensure that this IP is whitelisted under your NameCheap settings.'),
                        'required' => true,
                    ],
                ],
            ],
        ];
    }

    public static function getDomainFields(string $tld, string $action = 'register'): array
    {
        // ClientFence core patch: ask for .us eligibility on Namecheap registrations.
        return strtolower($tld) === '.us' && $action === 'register' ? self::usNexusFields() : [];
    }

    public function isDomainAvailable(Registrar_Domain $domain): bool
    {
        $params = [
            'DomainList' => strtolower((string) $domain->getSld()) . $domain->getTld(),
            'Command' => 'namecheap.domains.check',
        ];

        $result = $this->_makeRequest($params);

        if (isset($result->CommandResponse->DomainCheckResult['IsPremiumName']) && $result->CommandResponse->DomainCheckResult['IsPremiumName'] == 'true') {
            throw new Registrar_Exception('Premium domains cannot be registered.');
        }

        if (isset($result->CommandResponse->DomainCheckResult['Available']) && $result->CommandResponse->DomainCheckResult['Available'] == 'true') {
            return true;
        }

        return false;
    }

    /**
     * Perform call to Api.
     *
     * @param array  $params
     * @param string $method
     *
     * @return object
     *
     * @throws Registrar_Exception
     */
    protected function _makeRequest($params = [], $method = 'GET', bool $logResult = true)
    {
        $params = $this->includeAuthorizationParams($params);

        $client = $this->getHttpClient()->withOptions([
            'timeout' => 60,
        ]);

        $callUrl = $this->_getApiUrl();

        // ClientFence core patch: request URLs and transport errors contain registrar credentials.
        try {
            if ($method == 'POST') {
                $response = $client->request('POST', $callUrl, [
                    'body' => $this->_formatParams($params),
                ]);
                $this->getLog()->debug('API REQUEST: ' . $params['Command']);
            } else {
                $response = $client->request('GET', $callUrl . '?' . $this->_formatParams($params));
                $this->getLog()->debug('API REQUEST: ' . $params['Command']);
            }
            $data = $response->getContent();
        } catch (HttpExceptionInterface|TransportExceptionInterface $error) {
            $status = $error instanceof HttpExceptionInterface ? $error->getResponse()->getStatusCode() : 0;
            $e = new Registrar_Exception(':registrar command :command failed with HTTP status :status.', [':registrar' => 'Namecheap', ':command' => $params['Command'], ':status' => $status]);
            $this->getLog()->error($e->getMessage());

            throw $e;
        }

        // ClientFence core patch: the domain price list is megabytes long; it is not logged.
        if ($logResult) {
            // ClientFence core patch: domain replies can include private contact details.
            $this->getLog()->debug('API RESULT: ' . $data);
        }

        $result = simplexml_load_string($data);

        if (isset($result['Status']) && strtolower((string) $result['Status']) == 'error') {
            error_log('Namecheap error: ' . PHP_EOL . $result->Errors->Error);
            $placeholders = [':action:' => $params['Command'], ':type:' => 'Namecheap'];

            throw new Registrar_Exception('Failed to :action: with :type:, check the error logs for further details', $placeholders);
        }

        if (isset($result['Status']) && strtolower((string) $result['Status']) == 'failed') {
            error_log('Namecheap error: ' . PHP_EOL . $result->Errors->Error);
            $placeholders = [':action:' => $params['Command'], ':type:' => 'Namecheap'];

            throw new Registrar_Exception('Failed to :action: with :type:, check the error logs for further details', $placeholders);
        }

        return $result;
    }

    /**
     * Convert params to resellerClub format.
     *
     * @see http://manage.resellerclub.com/kb/answer/755
     *
     * @param array $params
     */
    private function _formatParams($params): string
    {
        foreach ($params as &$param) {
            if (is_bool($param)) {
                $param = ($param) ? 'true' : 'false';
            }
        }

        return http_build_query($params);
    }

    /**
     * Api URL.
     */
    private function _getApiUrl(): string
    {
        if ($this->isTestEnv()) {
            return 'https://api.sandbox.namecheap.com/xml.response';
        }

        return 'https://api.namecheap.com/xml.response';
    }

    public function isTestEnv()
    {
        return $this->_testMode;
    }

    public function includeAuthorizationParams(array $params): array
    {
        return ['ApiUser' => $this->config['api-user-id'], 'ApiKey' => $this->config['api-key'], 'UserName' => $this->config['username'], 'ClientIp' => $this->config['ip'], ...$params];
    }

    /**
     * @throws Registrar_Exception
     */
    public function modifyNs(Registrar_Domain $domain): bool
    {
        // get NS info
        $params = [
            'SLD' => $domain->getSld(),
            'TLD' => $domain->getTld($with_dot = false),
            'NameServers' => $domain->getNs1() . ',' . $domain->getNs2() . ',' . $domain->getNs3() . ',' . $domain->getNs4() . ',' . $domain->getNs5(),
            'Command' => 'namecheap.domains.dns.setCustom',
        ];

        $result = $this->_makeRequest($params);

        if (!isset($result->CommandResponse->DomainDNSSetCustomResult['Updated']) || $result->CommandResponse->DomainDNSSetCustomResult['Updated'] != 'true') {
            $placeholders = [':action:' => __trans('update nameservers'), ':type:' => 'Namecheap'];

            throw new Registrar_Exception('Failed to :action: with :type:, check the error logs for further details', $placeholders);
        }

        return true;
    }

    /**
     * @throws Registrar_Exception
     */
    public function modifyContact(Registrar_Domain $domain): bool
    {
        $params = [
            'Command' => 'namecheap.domains.setContacts',
            'DomainName' => strtolower((string) $domain->getSld()) . $domain->getTld(),
        ];

        // Set contact data
        foreach (['Registrant', 'Admin', 'Tech', 'AuxBilling'] as $contactType) {
            $c = $domain->getContactRegistrar();

            if ($contactType == 'Admin' && $domain->getContactAdmin() instanceof Registrar_Domain_Contact) {
                $c = $domain->getContactAdmin();
            }

            if ($contactType == 'Tech' && $domain->getContactTech() instanceof Registrar_Domain_Contact) {
                $c = $domain->getContactTech();
            }

            if ($contactType == 'AuxBilling' && $domain->getContactBilling() instanceof Registrar_Domain_Contact) {
                $c = $domain->getContactBilling();
            }

            $params[$contactType . 'FirstName'] = $c->getFirstName();
            $params[$contactType . 'LastName'] = $c->getLastName();
            $params[$contactType . 'EmailAddress'] = $c->getEmail();
            $params[$contactType . 'Phone'] = '+' . $c->getTelCc() . '.' . $c->getTel();
            $params[$contactType . 'Address1'] = $c->getAddress1();
            $params[$contactType . 'Address2'] = $c->getAddress2();
            $params[$contactType . 'City'] = $c->getCity();
            $params[$contactType . 'StateProvince'] = $c->getState();
            $params[$contactType . 'Country'] = $c->getCountry();
            $params[$contactType . 'PostalCode'] = $c->getZip();
        }
        $result = $this->_makeRequest($params);

        return $result->CommandResponse->DomainSetContactResult['IsSuccess'] == 'true';
    }

    /**
     * relying on domain->getEpp() to return user's input for Epp code.
     *
     * @throws Registrar_Exception
     */
    public function transferDomain(Registrar_Domain $domain): bool
    {
        $params = [
            'DomainName' => $domain->getName(),
            'Years' => '1',
            'EPPCode' => $domain->getEpp(),
            'Command' => 'namecheap.domains.transfer.create',
        ];

        $result = $this->_makeRequest($params);
        if (isset($result->CommandResponse->DomainTransferCreateResult['Transfer']) && $result->CommandResponse->DomainTransferCreateResult['Transfer'] == 'true') {
            return true;
        }

        return false;
    }

    /**
     * ClientFence core patch: where an incoming transfer stands (Registrar_TransferStatus, Servicedomain/DomainSync.php).
     * transfer.getStatus needs the transfer ID, which is not kept: the domain's newest transfer in the list is used.
     */
    public function getTransferStatus(Registrar_Domain $domain): array
    {
        $result = $this->_makeRequest([
            'Command' => 'namecheap.domains.transfer.getList',
            'ListType' => 'ALL',
            'SearchTerm' => $domain->getName(),
            'PageSize' => 100,
            'SortBy' => 'TRANSFERDATE_DESC',
        ]);
        $latest = null;
        foreach ($result->CommandResponse->TransferGetListResult->Transfer ?? [] as $transfer) {
            // The search term also matches longer names.
            if (strcasecmp((string) $transfer['Domainname'], $domain->getName()) === 0 && ($latest === null || (int) $transfer['ID'] > (int) $latest['ID'])) {
                $latest = $transfer;
            }
        }

        return ['status' => match (strtoupper((string) ($latest['Status'] ?? ''))) {
            'COMPLETED' => Registrar_TransferStatus::COMPLETED,
            'CANCELLED', 'CANCELED' => Registrar_TransferStatus::FAILED,
            default => Registrar_TransferStatus::PENDING,
        }, 'message' => (string) ($latest['StatusDescription'] ?? '')];
    }

    /**
     * Should return details of registered domain
     * If domain is not registered should throw Registrar_Exception.
     *
     * @throws Registrar_Exception
     */
    public function getDomainDetails(Registrar_Domain $domain): Registrar_Domain
    {
        $params = [
            'DomainName' => $domain->getName(),
            'Command' => 'namecheap.domains.getInfo',
        ];

        $result = $this->_makeRequest($params);

        // Namecheap returns these as "MM/DD/YYYY" strings, not Unix timestamps.
        $registrationTime = strtotime((string) $result->CommandResponse->DomainGetInfoResult->DomainDetails->CreatedDate);
        $expirationTime = strtotime((string) $result->CommandResponse->DomainGetInfoResult->DomainDetails->ExpiredDate);

        $domain->setRegistrationTime($registrationTime === false ? null : $registrationTime);
        $domain->setExpirationTime($expirationTime === false ? null : $expirationTime);
        $domain->setPrivacyEnabled((string) $result->CommandResponse->DomainGetInfoResult->Whoisguard['Enabled']);

        $params = [
            'DomainName' => $domain->getName(),
            'Command' => 'namecheap.domains.getContacts',
        ];

        $result = $this->_makeRequest($params);

        if (!isset($result->CommandResponse->DomainContactsResult)) {
            $placeholders = [':action:' => __trans('retrieve domain details'), ':type:' => 'Namecheap'];

            throw new Registrar_Exception('Failed to :action: with :type:, check the error logs for further details', $placeholders);
        }

        $contacts = $result->CommandResponse->DomainContactsResult;
        // create new Domain obj to return
        $newDomain = new Registrar_Domain();

        // set SLD and TLD
        $newDomain->setSld($domain->getSld());
        $newDomain->setTld($domain->getTld());
        $newDomain->setRegistrationTime($domain->getRegistrationTime());
        $newDomain->setExpirationTime($domain->getExpirationTime());

        // ClientFence core patch (CF-571): carry the local company and round-trip the phone format used by Namecheap.
        $registrarContact = (new Registrar_Domain_Contact())->setCompany($domain->getContactRegistrar()?->getCompany());
        $adminContact = new Registrar_Domain_Contact();
        $techContact = new Registrar_Domain_Contact();
        $billingContact = new Registrar_Domain_Contact();

        // Set contact data on our Domain obj using info from our API call
        foreach (['Registrant', 'Admin', 'Tech', 'AuxBilling'] as $contactType) {
            $contactApi = $contacts->Registrant;
            $contact = $registrarContact;

            if ($contactType == 'Admin') {
                $contactApi = $contacts->Admin;
                $contact = $adminContact;
            }
            if ($contactType == 'Tech') {
                $contactApi = $contacts->Tech;
                $contact = $techContact;
            }
            if ($contactType == 'AuxBilling') {
                $contactApi = $contacts->AuxBilling;
                $contact = $billingContact;
            }

            $contact->setFirstName((string) $contactApi->FirstName);
            $contact->setLastName((string) $contactApi->LastName);
            $contact->setEmail((string) $contactApi->EmailAddress);
            $phone = (string) $contactApi->Phone;
            if (preg_match('/^\+(\d+)\.(\d+)\z/', $phone, $parts)) {
                $contact->setTelCc($parts[1])->setTel($parts[2]);
            } else {
                $contact->setTel($phone);
            }
            $contact->setAddress1((string) $contactApi->Address1);
            $contact->setAddress2((string) $contactApi->Address2);
            $contact->setCity((string) $contactApi->City);
            $contact->setState((string) $contactApi->StateProvince);
            $contact->setCountry((string) $contactApi->Country);
            $contact->setZip((string) $contactApi->PostalCode);
        }

        $newDomain->setContactRegistrar($registrarContact);
        $newDomain->setContactAdmin($adminContact);
        $newDomain->setContactTech($techContact);
        $newDomain->setContactBilling($billingContact);

        // get NS info
        $params = [
            'SLD' => $newDomain->getSld(),
            'TLD' => $newDomain->getTld($with_dot = false),
            'Command' => 'namecheap.domains.dns.getList',
        ];

        $result = $this->_makeRequest($params);

        $NsArr = [];
        foreach ($result->CommandResponse->DomainDNSGetListResult->Nameserver ?? [] as $Nameserver) {
            $NsArr[] = $Nameserver;
        }

        for ($i = 1; $i <= 5; ++$i) {
            if (isset($NsArr[$i - 1])) {
                $newDomain->{'setNs' . $i}((string) $NsArr[$i - 1]);
            }
        }

        return $newDomain;
    }

    /**
     * Should return domain transfer code.
     *
     * @throws Registrar_Exception
     */
    public function getEpp(Registrar_Domain $domain): never
    {
        throw new Registrar_Exception(':type: does not support :action:', [':type:' => 'Namecheap', ':action:' => __trans('retrieving the transfer code')]);
    }

    /**
     * @throws Registrar_Exception
     */
    public function registerDomain(Registrar_Domain $domain): bool
    {
        $params = [
            'Command' => 'namecheap.domains.create',
            'DomainName' => strtolower((string) $domain->getSld()) . $domain->getTld(),
            'Years' => $domain->getRegistrationPeriod(),
        ];

        if ($domain->getNs1()) {
            // Add nameservers
            $nsList = [];
            $nsList[] = $domain->getNs1();
            $nsList[] = $domain->getNs2();
            if ($domain->getNs3()) {
                $nsList[] = $domain->getNs3();
            }
            if ($domain->getNs4()) {
                $nsList[] = $domain->getNs4();
            }
            if ($domain->getNs5()) {
                $nsList[] = $domain->getNs5();
            }
            $params['Nameservers'] = implode(',', $nsList);
        }

        // Set contact data
        foreach (['Registrant', 'Admin', 'Tech', 'AuxBilling'] as $contactType) {
            $c = $domain->getContactRegistrar();

            if ($contactType == 'Admin' && $domain->getContactAdmin() instanceof Registrar_Domain_Contact) {
                $c = $domain->getContactAdmin();
            }

            if ($contactType == 'Tech' && $domain->getContactTech() instanceof Registrar_Domain_Contact) {
                $c = $domain->getContactTech();
            }

            if ($contactType == 'AuxBilling' && $domain->getContactBilling() instanceof Registrar_Domain_Contact) {
                $c = $domain->getContactBilling();
            }

            $params[$contactType . 'FirstName'] = $c->getFirstName();
            $params[$contactType . 'LastName'] = $c->getLastName();
            $params[$contactType . 'EmailAddress'] = $c->getEmail();
            $params[$contactType . 'Phone'] = '+' . $c->getTelCc() . '.' . $c->getTel();
            $params[$contactType . 'Address1'] = $c->getAddress1();
            $params[$contactType . 'Address2'] = $c->getAddress2();
            $params[$contactType . 'City'] = $c->getCity();
            $params[$contactType . 'StateProvince'] = $c->getState();
            $params[$contactType . 'Country'] = $c->getCountry();
            $params[$contactType . 'PostalCode'] = $c->getZip();
        }
        $params['AddFreeWhoisguard'] = 'yes';

        if ($domain->getTld() == '.us') {
            // ClientFence core patch: send the Namecheap buyer's purpose and nexus.
            $fields = $domain->getFields();
            $params['RegistrantPurpose'] = $fields['app_purpose'] ?? 'P3';
            $params['RegistrantNexus'] = $fields['nexus_category'] ?? 'C11';
            if (in_array($params['RegistrantNexus'], ['C31', 'C32'], true) && isset($fields['nexus_country'])) {
                $params['RegistrantNexusCountry'] = strtoupper($fields['nexus_country']);
            }
        }

        if ($domain->getTld() == '.eu') {
            $params['EUAgreeWhoisPolicy'] = 'YES';
            $params['EUAgreeDeletePolicy'] = 'YES';
        }
        // passport for swedish identification
        if ($domain->getTld() == '.nu') {
            $params['NUOrgNo'] = $domain->getContactRegistrar()->getDocumentNr();
        }

        if ($domain->getTld() == '.co.uk' || $domain->getTld() == '.me.uk' || $domain->getTld() == '.org.uk') {
            if ($domain->getContactRegistrar()->getCountry() == 'UK') {
                $params['COUKLegalType'] = 'IND';
            } else {
                $params['COUKLegalType'] = 'FIND';
            }

            $params['COUKRegisteredfor'] = $domain->getContactRegistrar()->getName();
        }

        if ($domain->getTld() == '.fr') {
            $params['FRLegalType'] = 'Individual';
            $params['FRRegistrantBirthDate'] = $domain->getContactRegistrar()->getBirthday();
            $params['FRRegistrantBirthplace'] = $domain->getContactRegistrar()->getCountry();
        }

        $result = $this->_makeRequest($params);

        return isset($result->CommandResponse->DomainCreateResult['Registered'])
            && ($result->CommandResponse->DomainCreateResult['Registered'] == 'true');
    }

    /**
     * @throws Registrar_Exception
     */
    public function renewDomain(Registrar_Domain $domain): bool
    {
        $params = [
            'Command' => 'namecheap.domains.renew',
            'DomainName' => $domain->getName(),
            'Years' => $domain->getRegistrationPeriod(),
        ];

        $result = $this->_makeRequest($params);

        return isset($result->CommandResponse->DomainRenewResult['Renew'])
            && ($result->CommandResponse->DomainRenewResult['Renew'] == 'true');
    }

    /**
     * TODO: Implement this correctly.
     *
     * @throws Registrar_Exception
     */
    public function deleteDomain(Registrar_Domain $domain): never
    {
        throw new Registrar_Exception(':type: does not support :action:', [':type:' => 'Namecheap', ':action:' => __trans('deleting domains')]);
    }

    /**
     * @return string[]
     *
     * @throws Registrar_Exception
     */
    private function getPrivacyInfo(Registrar_Domain $domain)
    {
        $params = [
            'DomainName' => $domain->getName(),
            'Command' => 'namecheap.domains.getInfo',
        ];

        $result = $this->_makeRequest($params);

        if (isset($result->CommandResponse->DomainGetInfoResult->Whoisguard)) {
            return [
                'enabled' => $result->CommandResponse->DomainGetInfoResult->Whoisguard['Enabled'] == 'True',
                'id' => (string) $result->CommandResponse->DomainGetInfoResult->Whoisguard->ID,
            ];
        }
        $placeholders = [':action:' => __trans('retrieve privacy information'), ':type:' => 'Namecheap'];

        throw new Registrar_Exception('Failed to :action: with :type:, check the error logs for further details', $placeholders);
    }

    /**
     * @return bool
     *
     * @throws Registrar_Exception
     */
    public function enablePrivacyProtection(Registrar_Domain $domain)
    {
        $privacyInfo = $this->getPrivacyInfo($domain);

        if ($privacyInfo['enabled']) {
            return true;
        }

        $params = [
            'WhoisguardID' => $privacyInfo['id'],
            'ForwardedToEmail' => $domain->getContactRegistrar()->getEmail(),
            'Command' => 'namecheap.whoisguard.enable',
        ];

        $result = $this->_makeRequest($params);

        return isset($result->CommandResponse->WhoisguardEnableResult['isSuccess'])
            && $result->CommandResponse->WhoisguardEnableResult['isSuccess'] == 'true';
    }

    /**
     * @return bool
     *
     * @throws Registrar_Exception
     */
    public function disablePrivacyProtection(Registrar_Domain $domain)
    {
        $privacyInfo = $this->getPrivacyInfo($domain);

        if (!$privacyInfo['enabled']) {
            return true;
        }

        $params = [
            'WhoisguardID' => $privacyInfo['id'],
            'Command' => 'namecheap.whoisguard.disable',
        ];

        $result = $this->_makeRequest($params);

        return isset($result->CommandResponse->WhoisguardDisableResult['isSuccess'])
            && $result->CommandResponse->WhoisguardDisableResult['isSuccess'] == 'true';
    }

    /**
     * @throws Registrar_Exception
     */
    public function getLock(Registrar_Domain $domain): bool
    {
        $params = [
            'DomainName' => $domain->getName(),
            'Command' => 'namecheap.domains.getRegistrarLock',
        ];
        $result = $this->_makeRequest($params);
        if (!isset($result->CommandResponse->DomainGetRegistrarLockResult['RegistrarLockStatus'])) {
            $placeholders = [':action:' => __trans('get the domain lock status'), ':type:' => 'Namecheap'];

            throw new Registrar_Exception('Failed to :action: with :type:, check the error logs for further details', $placeholders);
        }

        return $result->CommandResponse->DomainGetRegistrarLockResult['RegistrarLockStatus'] == 'true';
    }

    /**
     * @throws Registrar_Exception
     */
    public function lock(Registrar_Domain $domain): bool
    {
        if ($this->getLock($domain) == 'true') {
            return true;
        }

        $params = [
            'DomainName' => $domain->getName(),
            'LockAction' => 'LOCK',
            'Command' => 'namecheap.domains.setRegistrarLock',
        ];

        $result = $this->_makeRequest($params);
        if (!isset($result->CommandResponse->DomainSetRegistrarLockResult['IsSuccess'])) {
            $placeholders = [':action:' => __trans('set the domain lock status'), ':type:' => 'Namecheap'];

            throw new Registrar_Exception('Failed to :action: with :type:, check the error logs for further details', $placeholders);
        }
        if ($result->CommandResponse->DomainSetRegistrarLockResult['IsSuccess'] == 'true') {
            $domain->setLocked('true');

            return true;
        }

        return false;
    }

    /**
     * @throws Registrar_Exception
     */
    public function unlock(Registrar_Domain $domain): bool
    {
        if (!$this->getLock($domain)) {
            return true;
        }

        $params = [
            'DomainName' => $domain->getName(),
            'LockAction' => 'UNLOCK',
            'Command' => 'namecheap.domains.setRegistrarLock',
        ];

        $result = $this->_makeRequest($params);
        if (!isset($result->CommandResponse->DomainSetRegistrarLockResult['IsSuccess'])) {
            $placeholders = [':action:' => __trans('set the domain lock status'), ':type:' => 'Namecheap'];

            throw new Registrar_Exception('Failed to :action: with :type:, check the error logs for further details', $placeholders);
        }
        if ($result->CommandResponse->DomainSetRegistrarLockResult['IsSuccess'] == 'true') {
            $domain->setLocked('false');

            return true;
        }

        return false;
    }

    /**
     * Checks if tld is compatible with namecheaps transfer api and
     * if the domain is not available for registration (meaning hopefully the client owns it).
     *
     * @throws Registrar_Exception
     */
    public function isDomaincanBeTransferred(Registrar_Domain $domain): bool
    {
        return in_array($domain->getTld(), [
            '.biz', '.ca', '.cc', '.co', '.co.uk', '.com', '.com.es',
            '.com.pe', '.es', '.in', '.info', '.me', '.me.uk', '.mobi', '.net', '.net.pe',
            '.nom.es', '.org', '.org.es', '.org.pe', '.org.uk', '.pe', '.tv', '.us',
        ])
            && !$this->isDomainAvailable($domain);
    }

    /**
     * ClientFence core patch: the account's one-year cost per action (Registrar_TldPrices, Servicedomain/PriceSync.php).
     * YourPrice is the account's own (tier) price; YourAdditonalCost (sic) is the ICANN fee Namecheap adds at purchase.
     */
    public function getTldPrices(array $tlds = []): array
    {
        $result = $this->_makeRequest(['Command' => 'namecheap.users.getPricing', 'ProductType' => 'DOMAIN'], 'GET', false);
        $currency = '';
        $prices = [];
        foreach ($result->CommandResponse->UserGetPricingResult->ProductType->ProductCategory ?? [] as $category) {
            $action = strtolower((string) $category['Name']);
            if (!in_array($action, ['register', 'renew', 'transfer'], true)) {
                continue;
            }
            foreach ($category->Product as $product) {
                $tld = '.' . strtolower((string) $product['Name']);
                foreach ($product->Price as $price) {
                    if ((string) $price['Duration'] === '1' && strtoupper((string) $price['DurationType']) === 'YEAR' && is_numeric((string) $price['YourPrice'])) {
                        $prices[$tld] ??= ['register' => null, 'renew' => null, 'transfer' => null];
                        $prices[$tld][$action] = (float) $price['YourPrice'] + (float) $price['YourAdditonalCost'];
                        $currency = $currency !== '' ? $currency : strtoupper((string) $price['Currency']);
                    }
                }
            }
        }
        if ($tlds !== []) {
            $prices = array_intersect_key($prices, array_flip($tlds));
        }

        return ['currency' => $currency !== '' ? $currency : 'USD', 'prices' => $prices, 'remaining' => []];
    }
}
