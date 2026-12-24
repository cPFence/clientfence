<?php

declare(strict_types=1);

use ClientFence\Mod\Client\IdDocuments;
use Tests\Support\StrictTemplateRenderer;

// ClientFence: a module that checks identities its own way (Client\IdDocuments::record()) takes the place of the upload.
function identityPage(string $slot, ?array $latest = null): string
{
    return (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Client/templates/client/mod_client_identity_page.html.twig', [
        'identity' => ['on' => true, 'needed' => true, 'required' => true, 'latest' => $latest, 'text' => '', 'held' => [], 'max_mb' => 10],
    ], widgets: static fn (string $name): string => $name === 'client.client.identity.upload' ? $slot : '');
}

test('the ID document page shows the check of a module in place of the upload, and the upload when no module has one now', function (): void {
    expect(identityPage('<button id="own-check">Check me</button>'))->toContain('<button id="own-check">Check me</button>')->not->toContain('data-cf-identity')
        ->and(identityPage(''))->toContain('data-cf-identity')
        ->and(identityPage("\n  \n"))->toContain('data-cf-identity')
        ->and(identityPage('<i></i>', ['status' => 'waiting', 'reason' => null, 'size' => 0]))->not->toContain('<i></i>')
        ->and(identityPage('<i></i>', ['status' => 'refused', 'reason' => 'Blurred.', 'size' => 9]))->toContain('Your last ID document was refused: Blurred. Please send a new one.', '<i></i>')
        // Nothing was sent to us: the result of the module's check.
        ->and(identityPage('<i></i>', ['status' => 'refused', 'reason' => 'Not readable.', 'size' => 0]))->toContain('Your ID check was not passed: Not readable.')->not->toContain('Please send a new one');
});

test('the banner asks for an upload only when the page has one', function (): void {
    $banner = static fn (string $slot, ?array $latest = null): string => (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Client/templates/client/widgets/mod_client_id_document_banner.html.twig', [
        'client' => ['client_id_document_status' => ['needed' => true, 'held' => [5], 'latest' => $latest]],
        'order' => ['id' => 5],
    ], widgets: static fn (): string => $slot);

    expect($banner('<button>Check me</button>'))->toContain('Your ID check is not complete yet.', '>ID document</a>')->not->toContain('Upload an ID document')->not->toContain('Check me')
        ->and($banner(''))->toContain('Upload an ID document to complete your order.', '>Upload an ID document</a>')
        ->and($banner('', ['status' => 'refused', 'reason' => 'Blurred.', 'size' => 9]))->toContain('Your last ID document was refused: Blurred.')
        ->and($banner('<i></i>', ['status' => 'refused', 'reason' => 'Not readable.', 'size' => 0]))->toContain('Your ID check was not passed: Not readable.');
});

test('the checkout says to upload only when no module has its own check', function (): void {
    $di = new Pimple\Container();
    $di['mod_service'] = $di->protect(static fn (): object => new class($di) {
        public function __construct(private readonly Pimple\Container $di)
        {
        }

        public function getSlotWidgets(string $slot): array
        {
            return $slot === 'client.client.identity.upload' ? $this->di['widgets'] : [];
        }
    });
    $di['widgets'] = [];
    expect(IdDocuments::ownCheck($di))->toBeFalse();
    $di['widgets'] = [['module' => 'example', 'template' => 'mod_example_check', 'priority' => 10]];
    expect(IdDocuments::ownCheck($di))->toBeTrue()
        // The checkout page picks its text by that answer.
        ->and(file_get_contents(PATH_THEMES . '/palisade/assets/src/js/checkout.js'))->toContain('own ? t.doneOwnCheck : t.doneIdDocument, own ? t.doneOwnCheckButton : t.doneIdButton')
        ->and(file_get_contents(PATH_THEMES . '/palisade/html/mod_order_product.html.twig'))->toContain("doneOwnCheck: 'Your ID check is not complete yet.'|trans", "doneOwnCheckButton: 'ID document'|trans");
});

test('the ID documents tab of staff lists a check without a file and gives a module its place', function (): void {
    $document = ['id' => 1, 'name' => 'Bank ID check', 'mime' => '', 'size' => 0, 'status' => 'waiting', 'reason' => null, 'created_at' => '2026-12-01 10:00:00', 'decided_at' => null, 'has_file' => 0, 'admin_name' => null];
    $html = (new StrictTemplateRenderer())->renderTemplate(PATH_MODS . '/Client/templates/admin/widgets/mod_client_id_documents_pane.html.twig', [
        'client' => ['id' => 7],
        'request' => ['id_documents_page' => '1', 'id_documents_per_page' => '10'],
        'admin' => new class([$document, ['id' => 2, 'name' => 'old.png', 'size' => 2097152, 'status' => 'refused'] + $document]) {
            public function __construct(private readonly array $documents)
            {
            }

            public function client_id_document_list(): array
            {
                return ['on' => true, 'documents' => $this->documents];
            }
        },
    ], widgets: static fn (string $name, array $context = []): string => "<i data-slot=\"{$name}\">{$context['client']['id']}</i>");

    expect($html)->toContain('Bank ID check', 'old.png', '2.00 MB', '<i data-slot="admin.client.id_documents.after">7</i>')->not->toContain('0.00 MB')
        ->and(substr_count($html, '(file deleted)'))->toBe(1);
});
