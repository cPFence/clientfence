<?php

declare(strict_types=1);

/**
 * ClientFence: ID documents (Client\IdDocuments) on in-memory SQLite with the real Crypt and a temporary folder:
 * who is asked (new clients, groups, held orders), the checkout hold, the upload checks (type, size, files an
 * hour), the encrypted private file and its download, the cron removal after the set days and the erase with the
 * client. Approving releasing only the checkouts that wait for nothing else is in Order's HoldsTest.
 */

use ClientFence\InformationException;
use ClientFence\Mod\Client\IdDocuments;
use ClientFence\Mod\Order\Holds;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** A 1x1 PNG. */
function idDocumentPng(): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
}

/** Client 9 signed up on 2026-11-10, client 8 long before; client 9 is in group 3 and has order 5, not set up yet. */
function idDocumentsDb(): Connection
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, created_at TEXT)');
    $db->executeStatement('CREATE TABLE client_group_members (client_id INTEGER, client_group_id INTEGER)');
    $db->executeStatement('CREATE TABLE client_order_hold (id INTEGER PRIMARY KEY AUTOINCREMENT, client_order_id INTEGER, client_id INTEGER, invoice_id INTEGER, reason TEXT, note TEXT, status TEXT, admin_id INTEGER, created_at TEXT, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE client_id_document (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER NOT NULL, name TEXT NOT NULL, stored_name TEXT, mime TEXT NOT NULL, size INTEGER NOT NULL, status TEXT NOT NULL, reason TEXT, admin_id INTEGER, created_at TEXT NOT NULL, decided_at TEXT)');
    $db->executeStatement('CREATE TABLE admin (id INTEGER PRIMARY KEY, name TEXT)');
    $db->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT)');
    $db->insert('client_order', ['id' => 5, 'client_id' => 9, 'status' => 'pending_setup']);
    $db->insert('client', ['id' => 9, 'first_name' => 'Ann', 'last_name' => 'Buyer', 'created_at' => '2026-11-10 09:00:00']);
    $db->insert('client', ['id' => 8, 'first_name' => 'Old', 'last_name' => 'Client', 'created_at' => '2020-01-01 00:00:00']);
    $db->insert('client_group_members', ['client_id' => 9, 'client_group_id' => 3]);

    return $db;
}

function idDocumentsDi(Connection $db, array $config): Pimple\Container
{
    $di = new Pimple\Container();
    $di['dbal'] = $db;
    $di['mod_config'] = $di->protect(fn (string $name): array => $name === 'client' ? $config : []);
    $di['filesystem'] = new Filesystem();
    $di['crypt'] = new ClientFence\Crypt();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['events_manager'] = idDocumentsEvents();

    return $di;
}

/** The real event manager with this listener of the checkout's event, as an active module has one (none: no module). */
function idDocumentsEvents(?callable $listener = null): ClientFence\EventManager
{
    return new class($listener) extends ClientFence\EventManager {
        public array $asked = [];

        public function __construct(private readonly mixed $listener)
        {
        }

        #[Override]
        public function fire($data)
        {
            $this->asked[] = $data;
            $event = new ClientFence\Event(null, $data['event'], $data['params']);
            $dispatcher = new ClientFence\EventDispatcher();
            if ($this->listener !== null) {
                $dispatcher->connect($data['event'], $this->listener);
            }
            $dispatcher->notify($event, empty($data['isolated']) ? null : static fn () => null);

            return $event->getReturnValue();
        }
    };
}

/** Runs $test with the ID document folder in a temporary place; removes it after. */
function withIdDocumentDir(callable $test): void
{
    $dir = sys_get_temp_dir() . '/cf-id-documents-' . bin2hex(random_bytes(4));
    putenv('CLIENTFENCE_ID_DOCUMENT_DIR=' . $dir);

    try {
        $test($dir);
    } finally {
        putenv('CLIENTFENCE_ID_DOCUMENT_DIR');
        (new Filesystem())->remove($dir);
    }
}

/** A file to upload, as the browser would send it. */
function idDocumentUpload(string $bytes, string $name): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'cf-id');
    file_put_contents($path, $bytes);

    return new UploadedFile($path, $name, null, null, true);
}

test('the three rules: clients who signed up after the rule, clients in the groups, clients with an order held by another check', function (): void {
    $db = idDocumentsDb();
    $new = idDocumentsDi($db, ['id_documents' => 'new', 'id_documents_since' => '2026-11-01 00:00:00']);
    $groups = idDocumentsDi($db, ['id_documents' => 'groups', 'id_documents_groups' => [3]]);
    $held = idDocumentsDi($db, ['id_documents' => 'held']);

    expect(IdDocuments::status($new, 9)['needed'])->toBeTrue()
        ->and(IdDocuments::status($new, 8)['needed'])->toBeFalse()
        ->and(IdDocuments::status($groups, 9)['needed'])->toBeTrue()
        ->and(IdDocuments::status($groups, 8)['needed'])->toBeFalse()
        ->and(IdDocuments::status($held, 9)['needed'])->toBeFalse();
    // An order held for the network asks for an ID; one held only for the ID document does not count here.
    Holds::add($db, [5], 9, null, Holds::REASON_NETWORK, 'HETZNER-AS (AS24940)');
    expect(IdDocuments::status($held, 9))->toMatchArray(['needed' => true, 'held' => [5]]);
});

test('off: nothing is asked, and the checkout reads no table', function (): void {
    expect(IdDocuments::hold(idDocumentsDi(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), []), 9, 5))->toBeNull()
        ->and(IdDocuments::status(idDocumentsDi(idDocumentsDb(), []), 9))->toMatchArray(['on' => false, 'needed' => false, 'required' => false, 'held' => []]);
});

test('a module can ask for the ID of a checkout while the rule is off; one that fails holds nothing', function (): void {
    $db = idDocumentsDb();
    $di = idDocumentsDi($db, []);
    unset($di['events_manager']);
    $di['events_manager'] = $events = idDocumentsEvents(static fn (ClientFence\Event $event) => $event->setReturnValue($event->getParameters()['cart_id'] === 5));

    expect(IdDocuments::hold($di, 9, 5))->toBe(['reason' => Holds::REASON_ID_DOCUMENT, 'note' => ''])
        ->and(IdDocuments::hold($di, 9, 6))->toBeNull()
        ->and($events->asked[0])->toBe(['event' => 'onClientCheckoutIdDocument', 'params' => ['client_id' => 9, 'cart_id' => 5], 'isolated' => true]);

    $db->insert('client_id_document', ['client_id' => 9, 'name' => 'id.png', 'mime' => 'image/png', 'size' => 1, 'status' => 'approved', 'created_at' => '2026-11-11 10:00:00']);
    expect(IdDocuments::hold($di, 9, 5))->toBeNull();

    $failing = idDocumentsDi(idDocumentsDb(), []);
    unset($failing['events_manager']);
    $failing['events_manager'] = idDocumentsEvents(static fn () => throw new RuntimeException('broken'));
    expect(IdDocuments::hold($failing, 9, 5))->toBeNull();
});

test('a client whose order is held for the ID uploads it and is decided while the rule is off', function (string $reason, string $note): void {
    withIdDocumentDir(function () use ($reason, $note): void {
        $db = idDocumentsDb();
        $di = idDocumentsDi($db, []);
        expect(fn () => IdDocuments::send($di, 9, [idDocumentUpload(idDocumentPng(), 'front.png')]))->toThrow(InformationException::class, 'No ID document is needed');

        Holds::add($db, [5], 9, null, $reason, $note);
        expect(IdDocuments::status($di, 9))->toMatchArray(['on' => true, 'needed' => true, 'required' => true, 'held' => [5]])
            // The next checkout is not held for it.
            ->and(IdDocuments::hold($di, 9, 5))->toBeNull();

        IdDocuments::send($di, 9, [idDocumentUpload(idDocumentPng(), 'front.png')]);
        expect(IdDocuments::status($di, 9))->toMatchArray(['on' => true, 'needed' => false, 'required' => true]);
        IdDocuments::refuse($di, 9, 1, 'Blurred.');
        expect(IdDocuments::status($di, 9)['needed'])->toBeTrue();
    });
})->with([[Holds::REASON_ID_DOCUMENT, ''], [Holds::REASON_NETWORK, 'HETZNER-AS (AS24940) [id_document]']]);

test('a checkout of an asked client waits for the ID document until one is approved; the held-orders rule adds no hold', function (): void {
    $db = idDocumentsDb();
    $di = idDocumentsDi($db, ['id_documents' => 'new', 'id_documents_since' => '2026-11-01 00:00:00']);

    expect(IdDocuments::hold($di, 9, 5))->toBe(['reason' => Holds::REASON_ID_DOCUMENT, 'note' => ''])
        ->and(IdDocuments::hold($di, 8, 5))->toBeNull()
        ->and(IdDocuments::hold(idDocumentsDi($db, ['id_documents' => 'held']), 9, 5))->toBeNull();
    $db->insert('client_id_document', ['client_id' => 9, 'name' => 'id.png', 'mime' => 'image/png', 'size' => 1, 'status' => 'approved', 'created_at' => '2026-11-11 10:00:00']);
    expect(IdDocuments::hold($di, 9, 5))->toBeNull();
});

test('a sent file is stored encrypted in the private folder and staff get the same bytes back', function (): void {
    withIdDocumentDir(function (string $dir): void {
        $db = idDocumentsDb();
        $di = idDocumentsDi($db, ['id_documents' => 'groups', 'id_documents_groups' => [3]]);
        $png = idDocumentPng();

        IdDocuments::send($di, 9, [idDocumentUpload($png, '../front.png'), null]);
        $row = $db->fetchAssociative('SELECT * FROM client_id_document');
        $path = $dir . '/9/' . $row['stored_name'];
        $stored = (string) file_get_contents($path);
        $back = '';
        IdDocuments::decryptFile($di['crypt'], $path, function (string $bytes) use (&$back): void {
            $back .= $bytes;
        });
        ob_start();
        IdDocuments::download($di, (int) $row['id'])->sendContent();
        $downloaded = (string) ob_get_clean();

        expect($row)->toMatchArray(['name' => 'front.png', 'mime' => 'image/png', 'size' => strlen($png), 'status' => 'waiting'])
            ->and(fileperms($path) & 0777)->toBe(0600)
            ->and(fileperms($dir . '/9') & 0777)->toBe(0700)
            ->and($stored)->toStartWith('v2:')
            ->and($stored)->not->toContain(substr(base64_encode($png), 0, 16))
            ->and($back)->toBe($png)
            ->and($downloaded)->toBe($png)
            // A second send waits for the decision.
            ->and(fn () => IdDocuments::send($di, 9, [idDocumentUpload($png, 'again.png')]))->toThrow(InformationException::class, 'being checked');
    });
});

test('only JPG, PNG, WebP or PDF by content, 10 MB each, two files, five an hour', function (): void {
    withIdDocumentDir(function (): void {
        $db = idDocumentsDb();
        $di = idDocumentsDi($db, ['id_documents' => 'groups', 'id_documents_groups' => [3]]);
        $png = idDocumentPng();
        $big = idDocumentUpload('', 'big.pdf');
        $handle = fopen($big->getPathname(), 'r+');
        ftruncate($handle, IdDocuments::MAX_BYTES + 1);
        fclose($handle);
        $big = new UploadedFile($big->getPathname(), 'big.pdf', null, null, true);

        expect(fn () => IdDocuments::send($di, 9, [idDocumentUpload('<?php echo 1;', 'id.png')]))->toThrow(InformationException::class, 'JPG, PNG or WebP')
            ->and(fn () => IdDocuments::send($di, 9, [$big]))->toThrow(InformationException::class, 'smaller than')
            ->and(fn () => IdDocuments::send($di, 9, [idDocumentUpload($png, 'a.png'), idDocumentUpload($png, 'b.png'), idDocumentUpload($png, 'c.png')]))->toThrow(InformationException::class, 'front')
            ->and(fn () => IdDocuments::send($di, 8, [idDocumentUpload($png, 'a.png')]))->toThrow(InformationException::class, 'No ID document is needed');
        foreach (range(1, 4) as $i) {
            $db->insert('client_id_document', ['client_id' => 9, 'name' => "old{$i}.png", 'mime' => 'image/png', 'size' => 1, 'status' => 'refused', 'created_at' => date('Y-m-d H:i:s', time() - 600)]);
        }
        expect(fn () => IdDocuments::send($di, 9, [idDocumentUpload($png, 'a.png'), idDocumentUpload($png, 'b.png')]))->toThrow(InformationException::class, 'last hour')
            ->and((int) $db->fetchOne("SELECT COUNT(*) FROM client_id_document WHERE status = 'waiting'"))->toBe(0);
    });
});

test('the cron removes the files the set days after the decision and keeps the records', function (): void {
    withIdDocumentDir(function (string $dir): void {
        $db = idDocumentsDb();
        $di = idDocumentsDi($db, ['id_documents' => 'groups', 'id_documents_groups' => [3], 'id_documents_days' => 30]);
        mkdir($dir . '/9', 0700, true);
        foreach (['old' => 31, 'recent' => 10] as $name => $days) {
            file_put_contents("{$dir}/9/{$name}", 'x');
            $db->insert('client_id_document', ['client_id' => 9, 'name' => "{$name}.png", 'stored_name' => $name, 'mime' => 'image/png', 'size' => 1, 'status' => 'approved', 'created_at' => '2026-10-01 10:00:00', 'decided_at' => date('Y-m-d H:i:s', time() - $days * 86400)]);
        }

        expect(IdDocuments::prune($di))->toBe(1)
            ->and(file_exists("{$dir}/9/old"))->toBeFalse()
            ->and(file_exists("{$dir}/9/recent"))->toBeTrue()
            ->and($db->fetchAllKeyValue('SELECT name, stored_name FROM client_id_document ORDER BY id'))->toBe(['old.png' => null, 'recent.png' => 'recent']);
    });
});

test('a deleted or anonymized client takes its ID documents with it', function (): void {
    withIdDocumentDir(function (string $dir): void {
        $db = idDocumentsDb();
        mkdir($dir . '/9', 0700, true);
        file_put_contents($dir . '/9/file', 'x');
        $db->insert('client_id_document', ['client_id' => 9, 'name' => 'id.png', 'stored_name' => 'file', 'mime' => 'image/png', 'size' => 1, 'status' => 'waiting', 'created_at' => '2026-11-11 10:00:00']);
        $db->insert('client_id_document', ['client_id' => 8, 'name' => 'other.png', 'mime' => 'image/png', 'size' => 1, 'status' => 'approved', 'created_at' => '2026-11-11 10:00:00']);

        IdDocuments::forgetClient($db, 9, new Filesystem());

        expect(is_dir($dir . '/9'))->toBeFalse()
            ->and($db->fetchFirstColumn('SELECT client_id FROM client_id_document'))->toBe([8]);
    });
});

test('refusing needs a reason the client reads; nothing waiting is an error', function (): void {
    $db = idDocumentsDb();
    $calls = [];
    $di = idDocumentsDi($db, ['id_documents' => 'groups', 'id_documents_groups' => [3]]);
    $email = new class($calls) {
        public function __construct(private array &$calls)
        {
        }

        public function sendTemplate(array $email): bool
        {
            $this->calls[] = [$email['code'], $email['to_client'], $email['reason']];

            return true;
        }
    };
    $di['mod_service'] = $di->protect(fn () => $email);
    $db->insert('client_id_document', ['client_id' => 9, 'name' => 'id.png', 'mime' => 'image/png', 'size' => 1, 'status' => 'waiting', 'created_at' => '2026-11-11 10:00:00']);

    expect(fn () => IdDocuments::refuse($di, 9, 1, ' '))->toThrow(InformationException::class, 'reason');
    IdDocuments::refuse($di, 9, 1, 'The photo is blurred.');

    expect($db->fetchAssociative('SELECT status, reason, admin_id FROM client_id_document'))->toBe(['status' => 'refused', 'reason' => 'The photo is blurred.', 'admin_id' => 1])
        ->and($calls)->toBe([['mod_client_id_document_refused', 9, 'The photo is blurred.']])
        ->and(IdDocuments::status($di, 9)['needed'])->toBeTrue()
        ->and(fn () => IdDocuments::refuse($di, 9, 1, 'Again'))->toThrow(InformationException::class, 'waiting');
});

test('the identity check of a module is a record without a file: staff decide an unclear one, a failed one has its reason, an approved client stays approved', function (): void {
    $db = idDocumentsDb();
    $di = idDocumentsDi($db, ['id_documents' => 'groups', 'id_documents_groups' => [3]]);
    $emails = [];
    $email = new class($emails) {
        public function __construct(private array &$emails)
        {
        }

        public function sendTemplate(array $email): bool
        {
            $this->emails[] = [$email['code'], $email['reason']];

            return true;
        }
    };
    $di['mod_service'] = $di->protect(fn () => $email);
    $rows = fn (): array => $db->fetchAllAssociative('SELECT name, status, reason FROM client_id_document ORDER BY id');

    IdDocuments::record($di, 9, IdDocuments::WAITING, 'Bank ID check');
    IdDocuments::record($di, 9, IdDocuments::WAITING, 'Bank ID check');
    expect($rows())->toBe([['name' => 'Bank ID check', 'status' => 'waiting', 'reason' => null]])
        ->and(IdDocuments::status($di, 9))->toMatchArray(['needed' => false, 'required' => true])
        ->and(IdDocuments::listFor($di, 9)[0])->toMatchArray(['has_file' => 0, 'size' => 0])
        ->and($emails)->toBe([]);

    // The final answer decides the one that waits.
    IdDocuments::record($di, 9, IdDocuments::REFUSED, 'Bank ID check', 'The check was not passed.');
    expect($rows())->toBe([['name' => 'Bank ID check', 'status' => 'refused', 'reason' => 'The check was not passed.']])
        ->and($emails)->toBe([['mod_client_id_document_refused', 'The check was not passed.']])
        ->and(IdDocuments::status($di, 9)['needed'])->toBeTrue();

    IdDocuments::record($di, 9, IdDocuments::APPROVED, 'Bank ID check');
    IdDocuments::record($di, 9, IdDocuments::REFUSED, 'Bank ID check', 'Too late.');
    expect(array_column($rows(), 'status'))->toBe(['refused', 'approved'])
        ->and(count($emails))->toBe(2)
        ->and(IdDocuments::hold($di, 9, 5))->toBeNull();
});

test('a hold whose order staff deleted or activated asks for nothing', function (string $change, array $config, string $reason): void {
    $db = idDocumentsDb();
    $di = idDocumentsDi($db, $config);
    Holds::add($db, [5], 9, null, $reason, '');
    expect(IdDocuments::status($di, 9))->toMatchArray(['needed' => true, 'held' => [5]]);

    $db->executeStatement($change);
    expect(IdDocuments::status($di, 9))->toMatchArray(['needed' => false, 'required' => false, 'held' => []]);
})->with(['deleted' => 'DELETE FROM client_order', 'activated' => "UPDATE client_order SET status = 'active'"])
    ->with(['an old hold, the rule off' => [[], Holds::REASON_ID_DOCUMENT], 'the held-orders rule' => [['id_documents' => 'held'], Holds::REASON_NETWORK]]);

test('a client who is asked by the rule sees only the orders that still wait', function (): void {
    $db = idDocumentsDb();
    $di = idDocumentsDi($db, ['id_documents' => 'groups', 'id_documents_groups' => [3]]);
    Holds::add($db, [4, 5], 9, null, Holds::REASON_ID_DOCUMENT, '');

    expect(IdDocuments::status($di, 9))->toMatchArray(['needed' => true, 'held' => [5]]);
});

test('a file that waits is left to staff when the identity check of a module fails, and approved when it passes; such checks do not use up the files of the hour', function (): void {
    withIdDocumentDir(function (): void {
        $db = idDocumentsDb();
        $di = idDocumentsDi($db, ['id_documents' => 'groups', 'id_documents_groups' => [3]]);
        for ($i = 0; $i < 30; ++$i) {
            $db->insert('client_id_document', ['client_id' => 9, 'name' => 'Bank ID check', 'mime' => '', 'size' => 0, 'status' => 'refused', 'created_at' => date('Y-m-d H:i:s')]);
        }
        IdDocuments::send($di, 9, [idDocumentUpload(idDocumentPng(), 'front.png')]);
        $file = fn (): array => $db->fetchAllAssociative('SELECT name, status FROM client_id_document WHERE id > 30');

        IdDocuments::record($di, 9, IdDocuments::REFUSED, 'Bank ID check', 'The check was not passed.');
        IdDocuments::record($di, 9, IdDocuments::WAITING, 'Bank ID check');
        expect($file())->toBe([['name' => 'front.png', 'status' => 'waiting']]);

        IdDocuments::record($di, 9, IdDocuments::APPROVED, 'Bank ID check');
        expect($file())->toBe([['name' => 'front.png', 'status' => 'approved']]);
    });
});

test('a client whose file cannot be stored reads that, not an unexpected error', function (): void {
    $db = idDocumentsDb();
    $di = idDocumentsDi($db, ['id_documents' => 'groups', 'id_documents_groups' => [3]]);
    // A folder below a file cannot be made.
    putenv('CLIENTFENCE_ID_DOCUMENT_DIR=' . __FILE__ . '/documents');
    try {
        expect(fn () => @IdDocuments::send($di, 9, [idDocumentUpload(idDocumentPng(), 'front.png')]))->toThrow(ClientFence\Exception::class, 'The ID document could not be stored.')
            ->and($db->fetchOne('SELECT COUNT(*) FROM client_id_document'))->toBe(0);
    } finally {
        putenv('CLIENTFENCE_ID_DOCUMENT_DIR');
    }
});
