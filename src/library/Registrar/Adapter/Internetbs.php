<?php

declare(strict_types=1);
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

class Registrar_Adapter_Internetbs extends Registrar_AdapterAbstract implements Registrar_TldPrices, Registrar_TransferStatus
{
    public $config = [
        'apikey' => null,
        'password' => null,
    ];

    public function __construct($options)
    {
        if (isset($options['apikey']) && !empty($options['apikey'])) {
            $this->config['apikey'] = $options['apikey'];
            unset($options['apikey']);
        } else {
            throw new Registrar_Exception(':domain_registrar is not fully configured. Please configure the :missing', [':domain_registrar' => 'Internetbs', ':missing' => 'API key'], 3001);
        }

        if (isset($options['password']) && !empty($options['password'])) {
            $this->config['password'] = $options['password'];
            unset($options['password']);
        } else {
            throw new Registrar_Exception(':domain_registrar is not fully configured. Please configure the :missing', [':domain_registrar' => 'Internetbs', ':missing' => 'API password'], 3001);
        }
    }

    public static function getConfig(): array
    {
        return [
            'label' => __trans('Manages domains on Internetbs via API'),
            'form' => [
                'apikey' => ['password', [
                    'label' => __trans('Internetbs API Key'),
                    'description' => __trans('Internetbs API Key'),
                    'required' => true,
                    'secret' => true,
                ],
                ],
                'password' => ['password', [
                    'label' => __trans('Internetbs API Password'),
                    'description' => __trans('Internetbs API Password'),
                    'required' => true,
                    'secret' => true,
                ],
                ],
            ],
        ];
    }

    public static function getDomainFields(string $tld, string $action = 'register'): array
    {
        // ClientFence core patch: ask for .us eligibility on Internet.bs registrations.
        return strtolower($tld) === '.us' && $action === 'register' ? self::usNexusFields() : [];
    }

    public function isDomainAvailable(Registrar_Domain $domain): bool
    {
        $params = [
            'domain' => $domain->getName(),
        ];

        $result = $this->_process('/Domain/Check', $params);

        return $result['status'] == 'AVAILABLE';
    }

    public function isDomaincanBeTransferred(Registrar_Domain $domain): bool
    {
        $params = [
            'domain' => $domain->getName(),
        ];

        $result = $this->_process('/Domain/Check', $params);

        // return true if status is UNAVAILABLE
        // For not supported TLDs, the status will be 'FAILURE'
        return $result['status'] == 'UNAVAILABLE';
    }

    public function modifyNs(Registrar_Domain $domain): bool
    {
        $params = [
            'domain' => $domain->getName(),
        ];

        $nsList = [];
        $nsList[] = $domain->getNs1();
        $nsList[] = $domain->getNs2();
        $nsList[] = $domain->getNs3();
        $nsList[] = $domain->getNs4();
        $nsList[] = $domain->getNs5();

        $params['ns_list'] = implode(',', $nsList);

        $result = $this->_process('/Domain/Update', $params);

        return $result['status'] == 'SUCCESS';
    }

    public function modifyContact(Registrar_Domain $domain): bool
    {
        $params = [
            'domain' => $domain->getName(),
        ];

        // Set contact data
        // ClientFence core patch (CF-240): each role gets its own contact (Registrar_AdapterAbstract::roleContact()).
        foreach (['Registrant' => 'registrant', 'Admin' => 'admin', 'Technical' => 'tech', 'Billing' => 'billing'] as $contactType => $role) {
            $rc = $this->roleContact($domain, $role);
            $params[$contactType . '_Organization'] = $rc->getCompany();
            $params[$contactType . '_FirstName'] = $rc->getFirstName();
            $params[$contactType . '_LastName'] = $rc->getLastName();
            $params[$contactType . '_Email'] = $rc->getEmail();
            $params[$contactType . '_PhoneNumber'] = '+' . $rc->getTelCc() . '.' . ClientFence\Tools::validatePhoneNumber((string) $rc->getTel());
            $params[$contactType . '_Street'] = $rc->getAddress1();
            $params[$contactType . '_Street2'] = $rc->getAddress2();
            $params[$contactType . '_Street3'] = $rc->getAddress3();
            $params[$contactType . '_City'] = $rc->getCity();
            $params[$contactType . '_CountryCode'] = $rc->getCountry();
            $params[$contactType . '_PostalCode'] = $rc->getZip();
            $params[$contactType . '_Language'] = 'en';
        }

        $result = $this->_process('/Domain/Update', $params);

        return $result['status'] == 'SUCCESS';
    }

    public function transferDomain(Registrar_Domain $domain): bool
    {
        $params = [
            'domain' => $domain->getName(),
        ];

        // Set contact data
        // ClientFence core patch (CF-240): each role gets its own contact (Registrar_AdapterAbstract::roleContact()).
        foreach (['Registrant' => 'registrant', 'Admin' => 'admin', 'Technical' => 'tech', 'Billing' => 'billing'] as $contactType => $role) {
            $rc = $this->roleContact($domain, $role);
            $params[$contactType . '_Organization'] = $rc->getCompany();
            $params[$contactType . '_FirstName'] = $rc->getFirstName();
            $params[$contactType . '_LastName'] = $rc->getLastName();
            $params[$contactType . '_Email'] = $rc->getEmail();
            $params[$contactType . '_PhoneNumber'] = '+' . $rc->getTelCc() . '.' . ClientFence\Tools::validatePhoneNumber((string) $rc->getTel());
            $params[$contactType . '_Street'] = $rc->getAddress1();
            $params[$contactType . '_Street2'] = $rc->getAddress2();
            $params[$contactType . '_Street3'] = $rc->getAddress3();
            $params[$contactType . '_City'] = $rc->getCity();
            $params[$contactType . '_CountryCode'] = $rc->getCountry();
            $params[$contactType . '_PostalCode'] = $rc->getZip();
            $params[$contactType . '_Language'] = 'en';
        }

        $params['transferauthinfo'] = $domain->getEpp();

        $result = $this->_process('/Domain/Transfer/Initiate', $params);

        // ClientFence core patch: an accepted transfer may await registry approval.
        return ($result['status'] == 'PENDING') || ($result['status'] == 'SUCCESS');
    }

    /**
     * ClientFence core patch: where an incoming transfer stands (Registrar_TransferStatus, Servicedomain/DomainSync.php).
     * Domain/Info shows PENDING TRANSFER until the name is in the account; it names no failed state.
     */
    public function getTransferStatus(Registrar_Domain $domain): array
    {
        $status = (string) ($this->_process('/Domain/Info', ['domain' => $domain->getName()])['domainstatus'] ?? '');

        return [
            'status' => in_array($status, ['REGISTERED', 'REGISTRAR LOCKED'], true) ? Registrar_TransferStatus::COMPLETED : Registrar_TransferStatus::PENDING,
            'message' => $status,
        ];
    }

    public function getDomainDetails(Registrar_Domain $domain)
    {
        $params = [
            'domain' => $domain->getName(),
        ];

        $result = $this->_process('/Domain/Info', $params);

        if ($result['status'] == 'SUCCESS') {
            return $this->_createDomainObj($result, $domain);
        }
        $placeholders = [':action:' => __trans('get domain details'), ':type:' => 'Internetbs'];

        throw new Registrar_Exception('Failed to :action: with :type:, check the error logs for further details', $placeholders);
    }

    public function deleteDomain(Registrar_Domain $domain): bool
    {
        try {
            $this->_process('/Domain/Update', ['domain' => $domain->getName(), 'AutoRenew' => 'NO']);
        } catch (Registrar_Exception|ExceptionInterface $e) {
            $this->getLog()->warn(sprintf('Internet.bs did not confirm auto-renewal is off for %s: %s', $domain->getName(), $e->getMessage()));
        }

        return true;
    }

    public function registerDomain(Registrar_Domain $domain): bool
    {
        $c = $domain->getContactRegistrar();

        $params = [
            'domain' => $domain->getName(),
            'period' => $domain->getRegistrationPeriod() . 'Y',
        ];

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
        $params['ns_list'] = implode(',', $nsList);

        // Set contact data
        // ClientFence core patch (CF-240): each role gets its own contact (Registrar_AdapterAbstract::roleContact()).
        foreach (['Registrant' => 'registrant', 'Admin' => 'admin', 'Technical' => 'tech', 'Billing' => 'billing'] as $contactType => $role) {
            $rc = $this->roleContact($domain, $role);
            $params[$contactType . '_Organization'] = $rc->getCompany();
            $params[$contactType . '_FirstName'] = $rc->getFirstName();
            $params[$contactType . '_LastName'] = $rc->getLastName();
            $params[$contactType . '_Email'] = $rc->getEmail();
            $params[$contactType . '_PhoneNumber'] = '+' . $rc->getTelCc() . '.' . ClientFence\Tools::validatePhoneNumber((string) $rc->getTel());
            $params[$contactType . '_Street'] = $rc->getAddress1();
            $params[$contactType . '_Street2'] = $rc->getAddress2();
            $params[$contactType . '_Street3'] = $rc->getAddress3();
            $params[$contactType . '_City'] = $rc->getCity();
            $params[$contactType . '_CountryCode'] = $rc->getCountry();
            $params[$contactType . '_PostalCode'] = $rc->getZip();
            $params[$contactType . '_Language'] = 'en';
        }

        if ($domain->getTld() == '.asia') {
            $params['Registrant_DotAsiaCedLocality'] = $c->getCountry();
            $params['Registrant_DotAsiaCedEntity'] = 'naturalPerson';
            $params['Registrant_DotAsiaCedIdForm'] = 'passport';
        }

        if ($domain->getTld() == '.fr' || $domain->getTld() == '.re') {
            $tm = random_int(100_000_000, 999_999_999);
            $params['registrant_dotFRContactEntityType'] = 'OTHER';
            $params['admin_dotFRContactEntityType'] = 'OTHER';
            $params['registrant_dotFRContactEntityName'] = $c->getName();
            $params['admin_dotFRContactEntityName'] = $this->roleContact($domain, 'admin')->getName();
            $params['registrant_dotFROtherContactEntity'] = $c->getName();
            $params['admin_dotFROtherContactEntity'] = $this->roleContact($domain, 'admin')->getName();
            $params['registrant_dotFRContactEntityTrademark'] = $tm;
            $params['admin_dotFRContactEntityTrademark'] = $tm;
        }

        if ($domain->getTld() == '.it') {
            $params['Registrant_dotitEntityType'] = 1;
            $params['Registrant_dotitNationality'] = $c->getCountry();
            $params['Registrant_dotitRegCode'] = $c->getDocumentNr();
            $params['Registrant_dotitHideWhois'] = ($domain->getPrivacyEnabled() ? 'YES' : 'NO');
            $params['Registrant_dotitProvince'] = $c->getState();
            for ($i = 1; $i < 5; ++$i) {
                $params['Registrant_dotItTerm' . $i] = 'YES';
            }
            $params['Registrant_clientIp'] = '1.1.1.1';
            $params['Admin_dotitProvince'] = $this->roleContact($domain, 'admin')->getState();
            $params['Technical_dotitProvince'] = $this->roleContact($domain, 'tech')->getState();
        }

        if ($domain->getTld() == '.us') {
            // ClientFence core patch: send the Internet.bs buyer's purpose and nexus.
            $fields = $domain->getFields();
            $params['Registrant_usPurpose'] = $fields['app_purpose'] ?? 'P3';
            $params['Registrant_usNexusCategory'] = $fields['nexus_category'] ?? 'C11';
            if (in_array($params['Registrant_usNexusCategory'], ['C31', 'C32'], true) && isset($fields['nexus_country'])) {
                $params['Registrant_usNexusCountry'] = strtoupper($fields['nexus_country']);
            }
        }

        $result = $this->_process('/Domain/Create', $params);

        return ($result['product_0_status'] == 'PENDING')
               || ($result['product_0_status'] == 'SUCCESS');
    }

    public function renewDomain(Registrar_Domain $domain): bool
    {
        // ClientFence core patch: Internet.bs otherwise defaults paid renewals to one year.
        $params = [
            'domain' => $domain->getName(),
            'period' => $domain->getRegistrationPeriod() . 'Y',
        ];

        $result = $this->_process('/Domain/Renew', $params);

        return ($result['product_0_status'] == 'PENDING') || ($result['product_0_status'] == 'SUCCESS'); // ClientFence core patch: retrying a pending renewal can renew twice.
    }

    public function enablePrivacyProtection(Registrar_Domain $domain): bool
    {
        $cmd = '/Domain/PrivateWhois/Enable';

        $params = [
            'domain' => $domain->getName(),
        ];

        $result = $this->_process($cmd, $params);

        return $result['status'] == 'SUCCESS';
    }

    public function disablePrivacyProtection(Registrar_Domain $domain): bool
    {
        $cmd = '/Domain/PrivateWhois/Disable';

        $params = [
            'domain' => $domain->getName(),
        ];

        $result = $this->_process($cmd, $params);

        return $result['status'] == 'SUCCESS';
    }

    public function getEpp(Registrar_Domain $domain)
    {
        $d = $this->getDomainDetails($domain);

        return $d->getEpp();
    }

    public function lock(Registrar_Domain $domain): bool
    {
        $cmd = '/Domain/RegistrarLock/Enable';
        $params = [
            'domain' => $domain->getName(),
        ];
        $result = $this->_process($cmd, $params);

        return $result['status'] == 'SUCCESS';
    }

    public function unlock(Registrar_Domain $domain): bool
    {
        $cmd = '/Domain/RegistrarLock/Disable';
        $params = [
            'domain' => $domain->getName(),
        ];
        $result = $this->_process($cmd, $params);

        return $result['status'] == 'SUCCESS';
    }

    /**
     * ClientFence core patch: the account's one-year cost per action (Registrar_TldPrices, Servicedomain/PriceSync.php),
     * from the price list (version 2: every product with its price per period), in the account's currency.
     */
    public function getTldPrices(array $tlds = []): array
    {
        $result = $this->_process('/Account/PriceList/Get', ['version' => 2, 'ResponseFormat' => 'JSON']);
        $actions = ['registration' => 'register', 'renewal' => 'renew', 'transfer' => 'transfer'];
        $prices = [];
        foreach (is_array($result['product'] ?? null) ? $result['product'] : [] as $product) {
            $action = $actions[$product['operation'] ?? ''] ?? null;
            $price = $product['period'][1] ?? null;
            if ($action !== null && is_numeric($price)) {
                $tld = '.' . strtolower(ltrim((string) ($product['type'] ?? ''), '.'));
                $prices[$tld] ??= ['register' => null, 'renew' => null, 'transfer' => null];
                $prices[$tld][$action] = (float) $price;
            }
        }
        if ($tlds !== []) {
            $prices = array_intersect_key($prices, array_flip($tlds));
        }
        $currency = strtoupper(trim((string) ($result['currency'] ?? '')));

        return ['currency' => $currency !== '' ? $currency : 'USD', 'prices' => $prices, 'remaining' => []];
    }

    /**
     * Runs an api command and returns parsed data.
     *
     * @param string $command
     *
     * @return array
     */
    private function _process($command, $params)
    {
        // Set authentication params
        $params['apikey'] = $this->config['apikey'];
        $params['password'] = $this->config['password'];

        $client = $this->getHttpClient();

        try {
            $response = $client->request('POST', $this->_getApiUrl() . $command, [
                'body' => $params,
            ]);
        } catch (HttpExceptionInterface $error) {
            $e = new Registrar_Exception("HttpClientException: {$error->getMessage()}.");
            $this->getLog()->error($e->getMessage());

            throw $e;
        }

        $data = $response->getContent();

        // ClientFence core patch: the price list nests products and periods, which only its JSON reply can carry.
        if (($params['ResponseFormat'] ?? null) === 'JSON') {
            $result = (array) json_decode($data, true);
            if (($result['status'] ?? '') === 'FAILURE') {
                throw new Registrar_Exception((string) ($result['message'] ?? ''));
            }

            return $result;
        }

        return $this->_parseResult($data);
    }

    /**
     * Parses data returned by request.
     *
     * @param string $data
     */
    private function _parseResult($data): array
    {
        $lines = explode("\n", $data);
        $result = [];

        foreach ($lines as $line) {
            [$varName, $value] = explode('=', $line);
            $result[strtolower(trim($varName))] = trim($value);
        }

        if (array_key_exists('status', $result)
            && ($result['status'] == 'FAILURE')) {
            throw new Registrar_Exception($result['message']);
        }

        if ($this->isTestEnv()) {
            error_log(print_r($result, true));
        }

        return $result;
    }

    public function isTestEnv()
    {
        return $this->_testMode;
    }

    /**
     * Api URL.
     */
    private function _getApiUrl(): string
    {
        if ($this->isTestEnv()) {
            return 'https://testapi.internet.bs';
        }

        return 'https://api.internet.bs';
    }

    /**
     * Creates domain object from received data array.
     *
     * @return Registrar_Domain
     */
    private function _createDomainObj($result, Registrar_Domain $domain)
    {
        $type = 'contacts_registrant_';
        // ClientFence core patch (0.8.9 port): registrar responses may omit optional contact fields.
        $tel = explode('.', (string) ($result[$type . 'phonenumber'] ?? ''), 2);
        $name = '';

        // domain specific
        if (array_key_exists($type . 'firstname', $result)) {
            $name = $result[$type . 'firstname'];
        }
        if (array_key_exists($type . 'lastname', $result)) {
            $name .= ' ' . $result[$type . 'lastname'];
        }

        if (!array_key_exists($type . 'organization', $result)) {
            $result[$type . 'organization'] = '';
        }
        if ($domain->getTld(false) == 'fr') {
            $name = $result[$type . 'dotfrcontactentityname'] ?? $name;
        }
        if ($domain->getTld() == 'it') {
            $result['transferauthinfo'] = '';
        }

        // ClientFence core patch (CF-571): keep the local state and avoid doubling the phone prefix on the next update.
        $c = new Registrar_Domain_Contact();
        $c->setName($name)
          ->setEmail($result[$type . 'email'] ?? '')
          ->setCompany($result[$type . 'organization'])
          ->setTel($tel[1] ?? '')
          ->setTelCc(ltrim($tel[0], '+'))
          ->setAddress1($result[$type . 'street'] ?? '')
          ->setAddress2($result[$type . 'street2'] ?? '')
          ->setAddress3($result[$type . 'street3'] ?? '')
          ->setCity($result[$type . 'city'] ?? '')
          ->setState($domain->getContactRegistrar()?->getState())
          ->setCountry($result[$type . 'country'] ?? '')
          ->setZip($result[$type . 'postalcode'] ?? '');

        if (isset($result['nameserver_0'])) {
            $domain->setNs1($result['nameserver_0']);
        }

        if (isset($result['nameserver_1'])) {
            $domain->setNs2($result['nameserver_1']);
        }

        if (isset($result['nameserver_2'])) {
            $domain->setNs3($result['nameserver_2']);
        }

        if (isset($result['nameserver_3'])) {
            $domain->setNs4($result['nameserver_3']);
        }

        if (isset($result['nameserver_4'])) {
            $domain->setNs5($result['nameserver_4']);
        }

        $privacy = 0;
        if (array_key_exists('privatewhois', $result)) {
            $privacy = ($result['privatewhois'] == 'FULL')
                        || ($result['privatewhois'] == 'PARTIAL');
        }

        $expirationTime = isset($result['expirationdate']) ? strtotime((string) $result['expirationdate']) : false;

        $domain->setExpirationTime($expirationTime === false ? null : $expirationTime);
        $domain->setPrivacyEnabled($privacy);
        $domain->setEpp($result['transferauthinfo'] ?? '');
        $domain->setContactRegistrar($c);

        return $domain;
    }
}
