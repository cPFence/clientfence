<?php

declare(strict_types=1);

use ClientFence\Mod\Email\Entity\EmailTemplate;
use ClientFence\Mod\Email\Entity\QueuedEmail;
use ClientFence\Mod\Email\Service;
use ClientFence\Site;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;

beforeEach(function (): void {
    $this->di = Tests\Helpers\container();
    $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 2) . '/Entity'], true);
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('ClientFence\\Tests\\DoctrineProxies');
    $this->em = new EntityManager($this->db, $config);
    (new SchemaTool($this->em))->createSchema([$this->em->getClassMetadata(QueuedEmail::class)]);
    $this->db->executeStatement('ALTER TABLE email_queue ADD site VARCHAR(255)');
    $this->di['em'] = $this->em;
    $this->di['dbal'] = $this->db;
    $this->di['logger'] = new Tests\Helpers\TestLogger();
    $shop = new class {
        public function siteByKey(string $key): ?Site
        {
            return $key === 'open' ? new Site('https://open.example.test/', 'open.example.test', $key) : null;
        }
    };
    $extension = Tests\Helpers\extensionServiceWithoutClientfence();
    $extension->allows('getCoreAndActiveModules')->andReturn(['shop']);
    $extension->allows('isExtensionActive')->with('mod', 'demo')->andReturn(false);
    $this->di['mod_service'] = $this->di->protect(Tests\Helpers\moduleService(['extension' => $extension, 'shop' => $shop]));
    $module = Mockery::mock(ClientFence\Module::class);
    $module->allows('hasManifest')->andReturn(true);
    $module->allows('getManifest')->andReturn(['sites' => true]);
    $module->allows('cannotRun')->andReturn(null);
    $module->allows('getConfig')->andReturn(['queue_once' => 1]);
    $this->di['mod'] = $this->di->protect(fn (): object => $module);
    $this->email = new Service();
    $this->email->setDi($this->di);
});

test('a closed brand gives the next limited mail batch to another brand', function (): void {
    foreach (['closed', 'open'] as $brand) {
        $this->email->sendMail('recipient@example.test', 'sender@example.test', $brand, 'Message');
        $this->db->update('email_queue', ['site' => 'shop/' . $brand], ['subject' => $brand]);
    }
    $this->email->batchSend();

    $closed = $this->db->fetchAssociative("SELECT status, tries FROM email_queue WHERE subject = 'closed'");
    expect($closed)->toBe(['status' => QueuedEmail::STATUS_SITE_WAIT, 'tries' => 0])
        ->and($this->email->getQueuedEmailRepository()->findDueBatch(1))->toBe([2]);
});

test('mail whose site wait is over still goes after newer due mail', function (): void {
    foreach (['closed', 'open'] as $brand) {
        $this->email->sendMail('recipient@example.test', 'sender@example.test', $brand, 'Message');
    }
    $this->db->update('email_queue', ['status' => QueuedEmail::STATUS_SITE_WAIT, 'updated_at' => '2000-01-01 00:00:00'], ['subject' => 'closed']);

    expect($this->email->getQueuedEmailRepository()->findDueBatch(2))->toBe([2, 1]);
});

test('a mailing goes after all other mail, also mail queued later and mail that failed once', function (): void {
    $this->email->sendMail('recipient@example.test', 'sender@example.test', 'mailing', 'Message', priority: -1);
    $this->email->sendMail('recipient@example.test', 'sender@example.test', 'failed', 'Message');
    $this->email->sendMail('recipient@example.test', 'sender@example.test', 'invoice', 'Message');
    $this->db->update('email_queue', ['status' => QueuedEmail::STATUS_FAILED, 'priority' => 0], ['subject' => 'failed']);

    expect($this->email->getQueuedEmailRepository()->findDueBatch(3))->toBe([3, 2, 1]);
});

test('a run keeps no email in memory once it is handled, also one that failed', function (): void {
    $module = Mockery::mock(ClientFence\Module::class);
    $module->allows('getConfig')->andReturn(['queue_once' => 0]);
    $this->di['mod'] = $this->di->protect(fn (): object => $module);
    foreach (['not an address', 'recipient@example.test', 'not an address'] as $recipient) {
        $this->email->sendMail($recipient, 'sender@example.test', 'mailing', 'Message');
    }
    $this->em->clear();

    $this->email->batchSend();

    expect($this->db->fetchFirstColumn('SELECT status FROM email_queue ORDER BY id'))->toBe(['failed', 'sending', 'failed'])
        ->and($this->em->getUnitOfWork()->size())->toBe(0);
});

test('a mailing email that is given up is a failed recipient, one that is tried again is not', function (string $queuedAt, string $status, int $left): void {
    $this->db->executeStatement('CREATE TABLE mod_massmailer_recipient (message_id INTEGER, client_id INTEGER, status TEXT, queue_id INTEGER)');
    $this->db->insert('mod_massmailer_recipient', ['message_id' => 1, 'client_id' => 3, 'status' => 'queued', 'queue_id' => 1]);
    $this->db->insert('mod_massmailer_recipient', ['message_id' => 1, 'client_id' => 4, 'status' => 'queued', 'queue_id' => 2]);
    $this->email->sendMail('not an address', 'sender@example.test', 'mailing', 'Message', priority: -1);
    $this->db->update('email_queue', ['tries' => 5, 'created_at' => $queuedAt], ['id' => 1]);
    $this->em->clear();

    $this->email->batchSend();

    expect($this->db->fetchFirstColumn('SELECT status FROM mod_massmailer_recipient ORDER BY client_id'))->toBe([$status, 'queued'])
        ->and((int) $this->db->fetchOne('SELECT COUNT(*) FROM email_queue'))->toBe($left);
})->with([
    'given up' => ['2020-01-01 00:00:00', 'failed', 0],
    'tried again' => [date('Y-m-d H:i:s'), 'queued', 1],
]);

test('giving up an email without the table of the mailing recipients does not stop the run', function (): void {
    $this->email->sendMail('not an address', 'sender@example.test', 'given up', 'Message');
    $this->email->sendMail('recipient@example.test', 'sender@example.test', 'next', 'Message');
    $this->db->update('email_queue', ['tries' => 5, 'created_at' => '2020-01-01 00:00:00'], ['id' => 1]);
    $this->em->clear();

    // One email per run (queue_once); a send outside production stops at 'sending'.
    $this->email->batchSend();
    $this->email->batchSend();

    expect($this->db->fetchAllKeyValue('SELECT subject, status FROM email_queue'))->toBe(['next' => 'sending']);
});

test('an email whose log copy cannot be saved leaves the queue, sent or given up', function (string $recipient, array $row): void {
    $activity = Mockery::mock(ClientFence\Mod\Activity\Service::class);
    $activity->shouldReceive('logEmail')->once()->andThrow(new RuntimeException("Data too long for column 'content_html'"));
    $modules = $this->di['mod_service'];
    $this->di['mod_service'] = $this->di->protect(fn (string $name, string $sub = ''): object => $name === 'activity' ? $activity : $modules($name, $sub));
    $module = Mockery::mock(ClientFence\Module::class);
    $module->allows('getConfig')->andReturn(['log_enabled' => 1, 'mailer' => 'custom', 'custom_dsn' => 'null://null']);
    $this->di['mod'] = $this->di->protect(fn (): object => $module);
    $this->email->sendMail($recipient, 'sender@example.test', 'large', 'Message');
    $this->db->update('email_queue', $row, ['id' => 1]);
    $this->em->clear();

    withAppEnv('prod', function (): void {
        $this->email->batchSend();
        $this->email->batchSend();
    });

    expect((int) $this->db->fetchOne('SELECT COUNT(*) FROM email_queue'))->toBe(0);
})->with([
    'sent' => ['recipient@example.test', ['tries' => 0]],
    'given up' => ['not an address', ['tries' => 5, 'created_at' => '2020-01-01 00:00:00']],
]);

test('queued ticket mail uses the help desk sender only while mailbox import is on', function (int $enabled, array $expected): void {
    $db = $this->db;
    (new SchemaTool($this->em))->createSchema([$this->em->getClassMetadata(EmailTemplate::class)]);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT)');
    $db->executeStatement('CREATE TABLE support_ticket (id INTEGER PRIMARY KEY, support_helpdesk_id INTEGER, client_id INTEGER, site TEXT)');
    $db->executeStatement('CREATE TABLE support_helpdesk (id INTEGER PRIMARY KEY, name TEXT, email TEXT)');
    $db->executeStatement('CREATE TABLE support_helpdesk_mail (helpdesk_id INTEGER PRIMARY KEY, enabled INTEGER, host TEXT, username TEXT)');
    $db->executeStatement('CREATE TABLE email_queue_reply_to (queue_id INTEGER PRIMARY KEY, reply_to TEXT, created_at TEXT)');
    $db->insert('support_ticket', ['id' => 7, 'support_helpdesk_id' => 2]);
    $db->insert('support_helpdesk', ['id' => 2, 'name' => 'Sales', 'email' => 'sales@example.test']);
    $db->insert('support_helpdesk_mail', ['helpdesk_id' => 2, 'enabled' => $enabled, 'host' => 'imap.example.test', 'username' => 'hidden@example.test']);

    $system = Mockery::mock();
    $system->allows('getParamValue')->with('company_email')->andReturn('office@example.test');
    $system->allows('getParamValue')->with('company_name')->andReturn('Acme Hosting');
    $system->shouldReceive('renderEmailSubjectString', 'renderEmailTplString')->andReturnArg(0);
    $this->di['mod_service'] = $this->di->protect(Tests\Helpers\moduleService(['system' => $system]));
    $this->di['is_cron'] = true;
    $this->email->sendTemplate(['code' => 'mod_support_ticket_staff_reply', 'to' => 'guest@example.test', 'ticket' => ['id' => 7]]);

    expect($db->fetchNumeric('SELECT q.sender, q.from_name, r.reply_to FROM email_queue q LEFT JOIN email_queue_reply_to r ON r.queue_id = q.id'))->toBe($expected);
})->with([
    'import on' => [1, ['sales@example.test', 'Acme Hosting Sales', 'sales@example.test']],
    'import off' => [0, ['office@example.test', 'Acme Hosting', null]],
]);

test('a paid-invoice email is queued for its unavailable stored brand', function (): void {
    $this->db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT)');
    $this->db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT)');
    $this->db->insert('client', ['id' => 9, 'site' => 'shop/open']);
    $this->db->insert('invoice', ['id' => 7, 'client_id' => 9, 'site' => 'shop/closed']);
    $data = ['code' => 'mod_invoice_paid', 'to_client' => 9, 'invoice' => ['id' => 7], 'send_now' => true];
    $crypt = Mockery::mock(ClientFence\Crypt::class);
    $crypt->expects('encrypt')->with(json_encode($data, JSON_THROW_ON_ERROR))->andReturn('encrypted inputs');
    $this->di['crypt'] = $crypt;

    expect($this->email->sendTemplate($data))->toBeTrue()
        ->and($this->db->fetchAssociative('SELECT site, status, content FROM email_queue'))->toBe([
            'site' => 'shop/closed',
            'status' => QueuedEmail::STATUS_TEMPLATE_WAIT,
            'content' => 'encrypted inputs',
        ]);
});

test('a sign-in email asked for on the main site for an account whose brand is down is built on the main site; on a brand it is still refused', function (): void {
    $this->db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT)');
    $this->db->insert('client', ['id' => 9, 'site' => 'shop/closed']);
    $sites = [];
    $templates = Mockery::mock(ClientFence\Mod\Email\Repository\EmailTemplateRepository::class);
    $templates->allows('findOneByActionCode')->andReturnUsing(function () use (&$sites): never {
        $sites[] = Site::current($this->di)->key;

        throw new LogicException('built');
    });
    (new ReflectionProperty(Service::class, 'templateRepository'))->setValue($this->email, $templates);
    $data = ['code' => 'mod_client_password_reset_request', 'to_client' => 9, 'hash' => 'h', 'send_now' => true];

    expect(fn () => $this->email->sendTemplate($data))->toThrow(LogicException::class, 'built')
        ->and($sites)->toBe([null]);
    $this->di['site'] = new Site('https://open.example.test/', 'open.example.test', 'shop/open');
    expect(fn () => $this->email->sendTemplate($data))->toThrow(ClientFence\SiteUnavailableException::class)
        ->and($sites)->toBe([null]);
});

function siteQueueStaff(): Model_Admin
{
    $staff = new Model_Admin();
    $staff->loadBean(new Tests\Helpers\DummyBean());
    $staff->id = 3;
    $staff->name = 'Ann';

    return $staff;
}

test('a built email waiting for a down site keeps its site (it carries that site\'s sender), as one of an available site or the main site', function (): void {
    foreach (['closed' => 'shop/closed', 'open' => 'shop/open', 'main' => null] as $subject => $key) {
        $this->email->sendMail('recipient@example.test', 'sender@example.test', $subject, 'Message');
        $this->db->update('email_queue', ['site' => $key], ['subject' => $subject]);
    }
    $this->db->update('email_queue', ['status' => QueuedEmail::STATUS_SITE_WAIT, 'updated_at' => date('Y-m-d H:i:s')], ['subject' => 'closed']);
    $id = fn (string $subject): int => (int) $this->db->fetchOne('SELECT id FROM email_queue WHERE subject = ?', [$subject]);
    $sites = fn (): array => $this->db->fetchAllKeyValue('SELECT subject, site FROM email_queue ORDER BY id');

    expect(fn () => ClientFence\Mod\Email\SiteMail::deliverySite($this->di, $id('closed')))->toThrow(ClientFence\SiteUnavailableException::class)
        ->and(fn () => $this->email->moveQueuedToPrimary($id('open'), siteQueueStaff()))->toThrow(ClientFence\InformationException::class)
        ->and(fn () => $this->email->moveQueuedToPrimary($id('main'), siteQueueStaff()))->toThrow(ClientFence\InformationException::class)
        ->and(fn () => $this->email->moveQueuedToPrimary($id('closed'), siteQueueStaff()))->toThrow(ClientFence\InformationException::class, 'still waiting to be built')
        ->and($sites())->toBe(['closed' => 'shop/closed', 'open' => 'shop/open', 'main' => null])
        ->and($this->db->fetchOne("SELECT status FROM email_queue WHERE subject = 'closed'"))->toBe(QueuedEmail::STATUS_SITE_WAIT);
});

test('an email waiting to be built for a down site is built on the main site on the next cron run once staff move it; its invoice stays where it is', function (): void {
    $this->db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT)');
    $this->db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT)');
    $this->db->insert('client', ['id' => 9, 'site' => 'shop/closed']);
    $this->db->insert('invoice', ['id' => 7, 'client_id' => 9, 'site' => 'shop/closed']);
    $data = ['code' => 'mod_invoice_paid', 'to_client' => 9, 'invoice' => ['id' => 7]];
    $crypt = Mockery::mock(ClientFence\Crypt::class);
    $crypt->allows('encrypt')->andReturn('encrypted inputs');
    $crypt->allows('decrypt')->with('encrypted inputs')->andReturn(json_encode($data, JSON_THROW_ON_ERROR));
    $this->di['crypt'] = $crypt;
    $built = [];
    $templates = Mockery::mock(ClientFence\Mod\Email\Repository\EmailTemplateRepository::class);
    $templates->allows('findOneByActionCode')->andReturnUsing(function () use (&$built): never {
        $built[] = Site::current($this->di)->key;

        throw new LogicException('built');
    });
    (new ReflectionProperty(Service::class, 'templateRepository'))->setValue($this->email, $templates);
    $this->email->sendTemplate($data);
    $id = (int) $this->db->fetchOne('SELECT id FROM email_queue');

    // Just queued: the cron run leaves it waiting.
    $this->email->batchSend();
    expect($built)->toBe([]);

    $this->email->moveQueuedToPrimary($id, siteQueueStaff());
    $this->em->clear();
    $this->email->batchSend();

    expect($built)->toBe([null])
        ->and($this->db->fetchOne('SELECT site FROM email_queue WHERE id = ?', [$id]))->toBeNull()
        ->and($this->db->fetchOne('SELECT site FROM invoice WHERE id = 7'))->toBe('shop/closed')
        ->and($this->db->fetchOne('SELECT site FROM client WHERE id = 9'))->toBe('shop/closed')
        ->and($this->di['logger']->calls)->toContain(['method' => 'info', 'params' => ['%s #%d moved from site %s to the main site by staff member %s (#%d)', 'Queued email', $id, 'shop/closed', 'Ann', 3]])
        // Moved once: its site serves now, so a second move is refused.
        ->and(fn () => $this->email->moveQueuedToPrimary($id, siteQueueStaff()))->toThrow(ClientFence\InformationException::class);
});

test('moving a queued email to the main site needs the right to send emails', function (): void {
    $staff = Mockery::mock(ClientFence\Mod\Staff\Service::class);
    $staff->allows('checkPermissionsAndThrowException')->with('email', 'send_emails', null, Mockery::any())->andThrow(new ClientFence\InformationException('You need the "email.send_emails" permission to perform this action', null, 403));
    $services = $this->di['mod_service'];
    $this->di['mod_service'] = $this->di->protect(fn (string $name = '', string $sub = ''): object => strtolower($name) === 'staff' ? $staff : $services($name, $sub));
    $this->email->sendMail('recipient@example.test', 'sender@example.test', 'closed', 'Message');
    $this->db->update('email_queue', ['site' => 'shop/closed'], ['subject' => 'closed']);
    $api = new ClientFence\Mod\Email\Api\Admin();
    $api->setDi($this->di);
    $api->setService($this->email);
    $api->setIdentity(siteQueueStaff());

    expect(fn () => $api->queue_move_to_main_site(['id' => 1]))->toThrow(ClientFence\InformationException::class)
        ->and($this->db->fetchOne('SELECT site FROM email_queue'))->toBe('shop/closed');
});
