<?php

declare(strict_types=1);

// ClientFence: Translate::with() renders an email in its recipient's language and gives the page its own back.
test('Translate::with switches the language for the callback and restores it, also after an error', function (): void {
    $previous = Locale::getDefault();
    (new ClientFence\Translate())->setLocale('en_US')->setup();
    try {
        expect(ClientFence\Translate::with('de_DE', static fn (): string => _gettext('Invoice Number')))->toBe('Rechnungsnummer')
            ->and(Locale::getDefault())->toBe('en_US')
            ->and(static fn () => ClientFence\Translate::with('de_DE', static fn () => throw new RuntimeException('render failed')))->toThrow(RuntimeException::class, 'render failed')
            ->and(Locale::getDefault())->toBe('en_US')
            ->and(_gettext('Invoice Number'))->toBe('Invoice Number');
    } finally {
        (new ClientFence\Translate())->setLocale($previous ?: 'en_US')->setup();
    }
});

// ClientFence: a loop over the languages (Cookie Consent's built-in texts) kept every catalogue and ran out of memory.
test('Translate::with drops the catalogues it loaded and keeps the page language', function (): void {
    $previous = Locale::getDefault();
    (new ClientFence\Translate())->setLocale('en_US')->setup();
    $catalogues = static fn (): array => array_keys(Closure::bind(fn (): array => $this->domains, PhpMyAdmin\MoTranslator\Loader::getInstance(), PhpMyAdmin\MoTranslator\Loader::class)());
    try {
        $before = $catalogues();
        foreach (['de_DE', 'fr_FR', 'es_ES'] as $locale) {
            ClientFence\Translate::with($locale, static fn (): string => _gettext('Invoice Number'));
        }

        expect($catalogues())->toBe($before)
            ->and(ClientFence\Translate::with('de_DE', static fn (): string => _gettext('Invoice Number')))->toBe('Rechnungsnummer')
            ->and(_gettext('Invoice Number'))->toBe('Invoice Number');
    } finally {
        (new ClientFence\Translate())->setLocale($previous ?: 'en_US')->setup();
    }
});
