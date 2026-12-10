<?php

declare(strict_types=1);

/**
 * ClientFence: ticket attachments in the Support module (TicketFiles.php).
 */

use ClientFence\Mod\Client\Users;
use ClientFence\Mod\Support\TicketFiles;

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

test('ticket files take the files per message and largest file settings, the defaults when blank', function (array $setting, int $files, int $mb): void {
    $di = container();
    $di['mod_config'] = $di->protect(fn (string $name): array => $setting);

    expect(TicketFiles::rules($di))->toMatchArray(['max_files' => $files, 'max_bytes' => $mb * 1024 * 1024, 'max_mb' => $mb]);
})->with([
    'not set' => [[], 5, 10],
    'blank' => [['ticket_files_max' => '', 'ticket_file_max_mb' => ''], 5, 10],
    'set' => [['ticket_files_max' => '8', 'ticket_file_max_mb' => '25'], 8, 25],
    'over the highest value' => [['ticket_files_max' => '50', 'ticket_file_max_mb' => '500'], 20, 100],
    'zero or not a number' => [['ticket_files_max' => '0', 'ticket_file_max_mb' => 'x'], 5, 10],
]);

test('saving the limits checks their range; blank goes back to the defaults; left out keeps them', function (): void {
    $di = container();
    $extension = new class {
        public array $config = ['ticket_files_max' => '8', 'ticket_file_max_mb' => '25', 'ticket_files_days' => '180'];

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
    expect($extension->config)->toMatchArray(['ticket_files_max' => '8', 'ticket_file_max_mb' => '25']);
    $api->ticket_files_update(['ticket_files_days' => '30', 'ticket_files_max' => ' 12 ', 'ticket_file_max_mb' => '']);
    expect($extension->config)->toMatchArray(['ticket_files_max' => '12', 'ticket_file_max_mb' => '']);
    foreach ([['ticket_files_max' => '21'], ['ticket_files_max' => '0'], ['ticket_file_max_mb' => '101'], ['ticket_file_max_mb' => '2.5']] as $bad) {
        expect(fn () => $api->ticket_files_update(['ticket_files_days' => '30'] + $bad))->toThrow(ClientFence\InformationException::class, 'files per message');
    }
    expect($extension->config)->toMatchArray(['ticket_files_max' => '12', 'ticket_file_max_mb' => '']);
});
