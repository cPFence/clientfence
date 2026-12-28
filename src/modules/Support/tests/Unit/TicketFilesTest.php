<?php

declare(strict_types=1);

/**
 * ClientFence: ticket attachments in the Support module (TicketFiles.php).
 */

use ClientFence\Mod\Client\Users;
use ClientFence\Mod\Support\Api\Admin;
use ClientFence\Mod\Support\Entity\Helpdesk;
use ClientFence\Mod\Support\Entity\SupportTicket;
use ClientFence\Mod\Support\Entity\SupportTicketMessage;
use ClientFence\Mod\Support\Service;
use ClientFence\Mod\Support\TicketFiles;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use function Tests\Helpers\container;

/**
 * prune() with this "keep ticket files" setting: the cut-off date of the expiry query, or null
 * when files are kept.
 */
function ticketFilesPruneCutoff(?string $setting): ?string
{
    $cutoff = null;
    $connection = Mockery::mock(Doctrine\DBAL\Connection::class);
    $connection->shouldReceive('fetchAllAssociative')
        ->with(Mockery::on(fn (string $sql): bool => str_contains($sql, 'removed_at IS NULL AND created_at < ?')), Mockery::any())
        ->andReturnUsing(function (string $sql, array $params) use (&$cutoff): array {
            $cutoff = $params[0];

            return [];
        });
    $connection->shouldReceive('fetchAllAssociative')->andReturn([]);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($connection);
    $di = container();
    $di['em'] = $em;
    $di['mod_config'] = $di->protect(fn (string $name): array => $setting === null ? [] : ['ticket_files_days' => $setting]);

    TicketFiles::prune($di);

    return $cutoff;
}

test('sent ticket files are kept for the setting\'s days, 180 when it is blank, for good at 0', function (?string $setting, ?int $days): void {
    $cutoff = ticketFilesPruneCutoff($setting);

    if ($days === null) {
        expect($cutoff)->toBeNull();

        return;
    }
    expect(abs(strtotime((string) $cutoff) - (time() - $days * 86400)))->toBeLessThan(60);
})->with([
    'not set' => [null, TicketFiles::KEEP_DAYS],
    'blank' => ['', TicketFiles::KEEP_DAYS],
    'set' => ['30', 30],
    'kept' => ['0', null],
]);

test('a ticket file must have a type its extension allows', function (string $extension, string $mime, bool $fits): void {
    expect(TicketFiles::typeFits($extension, $mime))->toBe($fits);
})->with([
    'image' => ['png', 'image/png', true],
    'renamed html' => ['png', 'text/html', false],
    'log as text' => ['log', 'text/plain', true],
    'svg never' => ['svg', 'image/svg+xml', false],
]);

test('staff choose the allowed file types; pages, scripts and SVG are refused', function (): void {
    $refused = [];

    expect(TicketFiles::parseExtensions(" jpg, .PNG docx;docx\n7z svg html a/b ", $refused))->toBe(['jpg', 'png', 'docx', '7z'])
        ->and($refused)->toBe(['svg', 'html', 'a/b'])
        ->and(TicketFiles::parseExtensions(''))->toBe([]);
});

test('the allowed types setting refuses Windows programs and skips empty items', function (string $text, array $extensions, array $refusedItems): void {
    $refused = [];

    expect(TicketFiles::parseExtensions($text, $refused))->toBe($extensions)
        ->and($refused)->toBe($refusedItems);
})->with([
    'windows types' => ['pdf, EXE, .ps1, lnk', ['pdf'], ['exe', 'ps1', 'lnk']],
    'empty items' => ['. , .., pdf', ['pdf'], []],
    'Arabic and full-width commas, no-break space' => ["jpg،png，pdf\u{00A0}docx؛ PDF", ['jpg', 'png', 'pdf', 'docx'], []],
]);

test('ticket files take the allowed types setting, the default list when it is blank', function (?string $setting, array $extensions): void {
    $di = container();
    $di['mod_config'] = $di->protect(fn (string $name): array => $setting === null ? [] : ['ticket_file_types' => $setting]);

    expect(TicketFiles::extensions($di))->toBe($extensions)
        ->and(TicketFiles::rules($di)['accept'])->toBe(implode(',', array_map(fn (string $e): string => '.' . $e, $extensions)));
})->with([
    'not set' => [null, array_keys(TicketFiles::TYPES)],
    'blank' => ['', array_keys(TicketFiles::TYPES)],
    'set' => ['pdf, docx', ['pdf', 'docx']],
]);

test('an added type takes any content but a page, a script or SVG; a type left out is refused', function (string $extension, string $mime, bool $fits): void {
    expect(TicketFiles::typeFits($extension, $mime, ['png', 'docx']))->toBe($fits);
})->with([
    'added' => ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', true],
    'added, html inside' => ['docx', 'text/html', false],
    'added, svg inside' => ['docx', 'image/svg+xml', false],
    'added, Windows program inside' => ['docx', 'application/vnd.microsoft.portable-executable', false],
    'added, Windows program inside (older name)' => ['docx', 'application/x-dosexec', false],
    'known, checked' => ['png', 'text/html', false],
    'left out' => ['pdf', 'application/pdf', false],
]);

test('an image of a default type is shown, one with a type staff added is downloaded', function (string $name, string $disposition, string $contentType): void {
    $dir = sys_get_temp_dir() . '/ticket-files-' . bin2hex(random_bytes(4));
    mkdir($dir . '/7', 0o700, true);
    file_put_contents($dir . '/7/token', 'image');
    putenv('CLIENTFENCE_TICKET_FILES_DIR=' . $dir);

    try {
        $response = TicketFiles::response(['client_id' => 7, 'token' => 'token', 'name' => $name, 'mime' => 'image/jpeg']);
    } finally {
        putenv('CLIENTFENCE_TICKET_FILES_DIR');
        unlink($dir . '/7/token');
        rmdir($dir . '/7');
        rmdir($dir);
    }

    expect($response->headers->get('Content-Disposition'))->toStartWith($disposition)
        ->and($response->headers->get('Content-Type'))->toBe($contentType);
})->with([
    'default type' => ['photo.jpg', 'inline', 'image/jpeg'],
    'added type' => ['photo.jfif', 'attachment', 'application/octet-stream'],
]);

test('no files are attached to a ticket id of 0', function (): void {
    expect(TicketFiles::attachFromRequest(container(), 0, false))->toBe(0);
});

test('email attachments come first and small or repeated inline pictures are omitted silently', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE support_ticket_file (id INTEGER PRIMARY KEY, token TEXT, ticket_id INTEGER, message_id INTEGER, client_id INTEGER, uploader_kind TEXT, uploader_id INTEGER, session_hash TEXT, name TEXT, mime TEXT, size INTEGER, created_at TEXT, attached_at TEXT, removed_at TEXT)');
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di = container();
    $di['em'] = $em;
    $di['mod_config'] = $di->protect(fn (string $name): array => []);
    $png = static function (int $width): string {
        ob_start();
        imagepng(imagecreatetruecolor($width, 200));

        return (string) ob_get_clean();
    };
    $small = ['name' => 'icon.png', 'mime' => 'image/png', 'content' => $png(200), 'inline' => true];
    $screenshot = ['name' => 'screenshot.png', 'mime' => 'image/png', 'content' => $png(640), 'inline' => true];
    $attached = ['name' => 'attached.png', 'mime' => 'image/png', 'content' => $png(32), 'inline' => false];

    $dir = sys_get_temp_dir() . '/ticket-mail-' . bin2hex(random_bytes(8));
    $previous = getenv('CLIENTFENCE_TICKET_FILES_DIR');
    putenv('CLIENTFENCE_TICKET_FILES_DIR=' . $dir);
    try {
        $attachments = [...array_fill(0, 5, $small), $screenshot, $attached];
        expect(TicketFiles::attachFromMail($di, 5, 12, 1, $attachments))->toBe([])
            ->and($db->fetchFirstColumn('SELECT name FROM support_ticket_file ORDER BY id'))->toBe(['attached.png', 'screenshot.png']);

        expect(TicketFiles::attachFromMail($di, 5, 13, 2, [$screenshot]))->toBe([]);
        $db->update('support_ticket_file', ['removed_at' => '2026-01-01 00:00:00'], ['id' => 2]);
        unlink(TicketFiles::path(5, $db->fetchOne('SELECT token FROM support_ticket_file WHERE id = 2')));
        expect(TicketFiles::attachFromMail($di, 5, 13, 3, [$screenshot]))->toBe([])
            ->and($db->fetchFirstColumn('SELECT name FROM support_ticket_file ORDER BY id'))->toBe(['attached.png', 'screenshot.png']);
        expect(TicketFiles::attachFromMail($di, 6, 14, 4, [$screenshot]))->toBe([])
            ->and($db->fetchFirstColumn('SELECT name FROM support_ticket_file WHERE message_id = 4'))->toBe(['screenshot.png']);

        // A picture that staff uploaded is not one the client sent.
        $db->executeStatement('UPDATE support_ticket_file SET client_id = 7, uploader_kind = ? WHERE id = 2', ['admin']);
        TicketFiles::attachFromMail($di, 7, 17, 8, [$screenshot]);
        expect($db->fetchFirstColumn("SELECT message_id FROM support_ticket_file WHERE client_id = 7 AND uploader_kind = 'mail'"))->toBe([8]);

        // Guests share client 0: one guest's picture is not "sent before" by another.
        TicketFiles::attachFromMail($di, 0, 15, 6, [$small, $screenshot]);
        TicketFiles::attachFromMail($di, 0, 16, 7, [$screenshot]);
        expect($db->fetchFirstColumn('SELECT message_id FROM support_ticket_file WHERE client_id = 0'))->toBe([6, 7]);

        $screenshot['inline'] = false;
        expect(TicketFiles::attachFromMail($di, 5, 13, 5, [$screenshot]))->toBe([])
            ->and($db->fetchFirstColumn('SELECT name FROM support_ticket_file WHERE message_id = 5'))->toBe(['screenshot.png']);
    } finally {
        putenv($previous === false ? 'CLIENTFENCE_TICKET_FILES_DIR' : 'CLIENTFENCE_TICKET_FILES_DIR=' . $previous);
        $di['filesystem']->remove($dir);
    }
});

test('staff uploads are saved with the first message or the entire ticket rolls back', function (bool $refused): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $config = Doctrine\ORM\ORMSetup::createAttributeMetadataConfig([__DIR__ . '/../../Entity'], true);
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('ClientFence\\Tests\\DoctrineProxies');
    $em = new Doctrine\ORM\EntityManager($db, $config);
    (new Doctrine\ORM\Tools\SchemaTool($em))->createSchema(array_map($em->getClassMetadata(...), [Helpdesk::class, SupportTicket::class, SupportTicketMessage::class]));
    $db->executeStatement('CREATE TABLE support_ticket_file (token TEXT, ticket_id INTEGER, message_id INTEGER, client_id INTEGER, uploader_kind TEXT, uploader_id INTEGER, session_hash TEXT, name TEXT, mime TEXT, size INTEGER, created_at TEXT, attached_at TEXT, removed_at TEXT)');
    $helpdesk = new Helpdesk();
    $em->persist($helpdesk);
    $em->flush();
    $di = container();
    $di['em'] = $em;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $service = new Service();
    $service->setDi($di);
    $admin = new Model_Admin();
    $admin->loadBean(new Tests\Helpers\DummyBean());
    $admin->id = 7;
    $api = new Admin();
    $api->setDi($di);
    $api->setService($service);
    $api->setIdentity($admin);

    $dir = sys_get_temp_dir() . '/ticket-open-' . bin2hex(random_bytes(8));
    $previous = getenv('CLIENTFENCE_TICKET_FILES_DIR');
    putenv('CLIENTFENCE_TICKET_FILES_DIR=' . $dir);
    try {
        $data = ['subject' => 'Subject', 'content' => 'Content'];
        foreach ([5, $refused ? 6 : 5] as $clientId) {
            $di['filesystem']->dumpFile($dir . '/upload', 'Attachment contents');
            $di['request']->files->set('file', new UploadedFile($dir . '/upload', 'note.txt', test: true));
            $data['ticket_files'][] = $api->ticket_file_upload(['client_id' => $clientId])['id'];
        }
        $open = fn () => $service->ticketCreateForAdmin(5, $helpdesk, $data, $admin);
        if ($refused) {
            expect($open)->toThrow(ClientFence\InformationException::class, 'A file is no longer available for this client.')
                ->and($db->fetchOne('SELECT COUNT(*) FROM support_ticket'))->toBe(0)
                ->and($db->fetchOne('SELECT COUNT(message_id) FROM support_ticket_file'))->toBe(0);
        } else {
            $id = $open();
            $message = $db->fetchOne('SELECT id FROM support_ticket_message WHERE support_ticket_id = ?', [$id]);
            expect($db->fetchFirstColumn('SELECT message_id FROM support_ticket_file WHERE ticket_id = ?', [$id]))->toBe([$message, $message]);
        }
    } finally {
        putenv($previous === false ? 'CLIENTFENCE_TICKET_FILES_DIR' : 'CLIENTFENCE_TICKET_FILES_DIR=' . $previous);
        $di['filesystem']->remove($dir);
    }
})->with(['two files' => false, 'second file for another client' => true]);

test('tickets off blocks new uploads and waiting files even for staff with manage_tickets', function (): void {
    $di = container();
    $extension = Mockery::mock(ClientFence\Mod\Extension\Service::class);
    $extension->allows('getConfig')->with('mod_support')->andReturn(['tickets_enable' => 'false']);
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['extension' => $extension]));
    $service = new Service();
    $service->setDi($di);
    $api = new Admin();
    $api->setDi($di);
    $api->setService($service);
    $admin = new Model_Admin();
    $api->setIdentity($admin);
    $data = ['subject' => 'Subject', 'content' => 'Content', 'ticket_files' => [str_repeat('a', 32)]];

    expect(fn () => $api->ticket_file_upload(['client_id' => 5]))->toThrow(ClientFence\InformationException::class, 'Support tickets are turned off.')
        ->and(fn () => $service->ticketCreateForAdmin(5, new Helpdesk(), $data, $admin))->toThrow(ClientFence\InformationException::class, 'Support tickets are turned off.');
});

test('authorized users with tickets may attach files', function (): void {
    expect(Users::CALLS['support']['ticket_file_upload'])->toBe('tickets')
        ->and(Users::CALLS['support']['ticket_file_discard'])->toBe('tickets')
        ->and(Users::CALLS['client'])->not->toHaveKey('ticket_file_upload');
});

test('staff with support access cannot download files without ticket viewing permission', function (string $controllerClass, string $method): void {
    $staff = Mockery::mock(ClientFence\Mod\Staff\Service::class)->makePartial();
    $staff->shouldReceive('hasPermission')->byDefault()->andReturn(true);
    $staff->shouldReceive('hasPermission')->with(Mockery::any(), 'support', 'view', null)->andReturn(false);
    $auth = Mockery::mock(ClientFence\Authorization::class);
    $auth->shouldReceive('isClientLoggedIn')->andReturn(false);
    $auth->shouldReceive('isAdminLoggedIn')->andReturn(true);

    $di = container();
    $di['is_admin_logged'] = true;
    $di['auth'] = $auth;
    $di['mod_service'] = $di->protect(fn (string $name) => $staff);
    $controller = new $controllerClass();
    $controller->setDi($di);

    expect(fn () => $controller->$method(Mockery::mock(ClientFence\App::class), 'invalid'))
        ->toThrow(ClientFence\InformationException::class, 'support.view');
})->with([
    'admin ticket attachment' => [ClientFence\Mod\Support\Controller\Admin::class, 'get_ticket_file'],
    'client ticket attachment' => [ClientFence\Mod\Support\Controller\Client::class, 'get_ticket_file'],
    'payment receipt' => [ClientFence\Mod\Invoice\Controller\Client::class, 'get_receipt'],
]);

test('saving only the days keeps the allowed types; a blank list goes back to the default', function (): void {
    $di = container();
    $extension = new class {
        public array $config = ['ticket_file_types' => 'pdf, docx', 'ticket_files_days' => '180'];

        public function hasManagePermission(): void
        {
        }

        public function getConfig(): array
        {
            return $this->config;
        }

        public function setConfig(array $data): void
        {
            $this->config = $data;
        }
    };
    $di['mod_service'] = $di->protect(static fn (string $name): object => $extension);
    $di['logger'] = new class {
        public function info(string $message, mixed ...$args): void
        {
        }
    };
    $api = new ClientFence\Mod\Support\Api\Admin();
    $api->setDi($di);

    $api->ticket_files_update(['ticket_files_days' => '30']);
    expect($extension->config['ticket_file_types'])->toBe('pdf, docx')
        ->and($extension->config['ticket_files_days'])->toBe('30');
    $api->ticket_files_update(['ticket_files_days' => '30', 'ticket_file_types' => '']);
    expect($extension->config['ticket_file_types'])->toBe('');
});
