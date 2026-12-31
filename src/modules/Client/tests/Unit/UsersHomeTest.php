<?php

declare(strict_types=1);

use ClientFence\Mod\Client\Google;
use ClientFence\Mod\Client\Service;
use ClientFence\Mod\Client\Users;

use function Tests\Helpers\container;

// Authorized users, two-factor sign-in and Google sign-in live in the Client module.
test('Google sign-in reads its settings from the Client settings, with defaults', function (array $client, array $expected): void {
    $di = container();
    $di['mod_config'] = $di->protect(fn (string $name): array => $name === 'client' ? $client : ['google_signin' => '1']);

    expect(array_intersect_key(Google::config($di), $expected))->toEqual($expected);
})->with([
    'nothing saved' => [[], ['google_signin' => '0', 'google_mode' => 'both', 'google_client_id' => '']],
    'saved' => [['google_signin' => '1', 'google_mode' => 'signin', 'google_client_id' => 'x'], ['google_signin' => '1', 'google_mode' => 'signin', 'google_client_id' => 'x']],
    'empty means the default' => [['google_mode' => ''], ['google_mode' => 'both']],
    'other client settings are not Google settings' => [['disable_signup' => '1'], ['google_signin' => '0']],
]);

test('Google sign-in is off without a client id and secret', function (): void {
    $di = container();
    $di['mod_config'] = $di->protect(fn (string $name): array => $name === 'client' ? ['google_signin' => '1', 'google_client_id' => 'id'] : []);

    expect(Google::on($di))->toBeFalse();
});

test('authorized users reach their own calls in the client module', function (): void {
    // The bell: every user reads the account's notifications (filtered by page permission);
    // the order page reads the tax rate for any user who opens it.
    expect(Users::CALLS['clientfence'])->toBe(['notifications_get' => '*', 'notifications_read' => '*', 'notifications_dismiss' => '*', 'tax' => '*'])
        ->and(Users::CALLS['client']['user_session'])->toBe('*')
        ->and(Users::CALLS['client']['twofactor_setup'])->toBe('*')
        ->and(Users::CALLS['client']['google_link'])->toBe('*')
        ->and(Users::CALLS['client']['balance_get_list'])->toBe('invoices')
        // The Users page is the owner's: its calls are not listed.
        ->and(Users::CALLS['client'])->not->toHaveKey('users_get_list');
});

test('the client module shows the staff Users, Contacts, Affiliate and ID documents tabs, the ID banners, the marketing box and the Google buttons', function (): void {
    expect((new Service())->getWidgets())->toBe([
        ['slot' => 'admin.client.manage.tabs', 'template' => 'mod_client_users_tab'],
        ['slot' => 'admin.client.manage.panes', 'template' => 'mod_client_users_pane'],
        ['slot' => 'admin.client.manage.tabs', 'template' => 'mod_client_contacts_tab'],
        ['slot' => 'admin.client.manage.panes', 'template' => 'mod_client_contacts_pane'],
        ['slot' => 'admin.client.manage.tabs', 'template' => 'mod_client_affiliate_tab'],
        ['slot' => 'admin.client.manage.panes', 'template' => 'mod_client_affiliate_pane'],
        ['slot' => 'admin.client.manage.tabs', 'template' => 'mod_client_id_documents_tab'],
        ['slot' => 'admin.client.manage.panes', 'template' => 'mod_client_id_documents_pane'],
        ['slot' => 'client.index.dashboard.content.before', 'template' => 'mod_client_id_document_banner'],
        ['slot' => 'client.order.manage.content.start', 'template' => 'mod_client_id_document_banner'],
        ['slot' => 'client.page.signup.form.fields', 'template' => 'mod_client_signup_marketing'],
        ['slot' => 'client.page.login.form.after', 'template' => 'mod_client_google_button'],
        ['slot' => 'client.page.signup.form.after', 'template' => 'mod_client_google_signup_button'],
    ]);
});

test('the generic /client/<page> route cannot open the moved pages', function (): void {
    // ClientFence\Mod\Client\Controller\Client::get_client_page renders mod_client_<page> for [a-z0-9-]+.
    $dir = dirname(__DIR__, 2) . '/templates/client';
    foreach (['users', 'contacts', 'twofactor', 'google', 'no-access', 'user-profile', 'affiliates'] as $page) {
        expect(file_exists("{$dir}/mod_client_{$page}.html.twig"))->toBeFalse();
    }
});

test('no user, owner links included, sets the owner first password or profile after a Google sign-up', function (): void {
    expect(Users::OWNER_LOGIN_CALLS['client'])->toContain('google_password')
        ->and(Users::OWNER_LOGIN_CALLS['client'])->toContain('google_profile_update');
});

test('Google sign-in links only a client account whose email is confirmed; on the main site also one of a site that is down, while the email is in one pool only', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement("CREATE TABLE client (id INTEGER PRIMARY KEY, email TEXT, email_approved INTEGER, email_scope TEXT NOT NULL DEFAULT '', site TEXT)");
    $db->executeStatement('CREATE TABLE client_user (id INTEGER PRIMARY KEY, email TEXT)');
    // Without a site module the former site "shop/b" is down: its stored key is the main site's.
    $db->executeStatement("INSERT INTO client VALUES (1, 'confirmed@example.com', 1, '', NULL), (2, 'unconfirmed@example.com', NULL, '', NULL), (3, 'zero@example.com', 0, '', NULL),
        (4, 'brand@example.com', 1, 'shop/b', 'shop/b'), (5, 'both@example.com', 1, '', NULL), (6, 'both@example.com', 1, 'shop/b', 'shop/b')");
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di = container();
    $di['em'] = $em;
    $di['mod_config'] = $di->protect(fn (string $name): array => ['google_signin' => '1', 'google_mode' => 'signin']);
    $match = new ReflectionMethod(Google::class, 'matchEmail');
    $claims = static fn (string $email): array => ['sub' => 's', 'email' => $email, 'email_verified' => true];

    expect($match->invoke(null, $di, $claims('confirmed@example.com')))->toBe(['client', 1])
        ->and($match->invoke(null, $di, $claims('brand@example.com')))->toBe(['client', 4])
        // The email in two pools: no guess.
        ->and(fn () => $match->invoke(null, $di, $claims('both@example.com')))->toThrow(ClientFence\InformationException::class, 'More than one sign-in here uses this email.')
        ->and(fn () => $match->invoke(null, $di, $claims('unconfirmed@example.com')))->toThrow(ClientFence\InformationException::class, 'not confirmed')
        ->and(fn () => $match->invoke(null, $di, $claims('zero@example.com')))->toThrow(ClientFence\InformationException::class, 'not confirmed');
});

test('a Google account signs in the login it is linked to that the site may pick; two such accounts, or a linked one whose email the site may pick twice, are refused; an authorized user\'s link counts in every pool', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement("CREATE TABLE client (id INTEGER PRIMARY KEY, email TEXT, email_scope TEXT NOT NULL DEFAULT '', site TEXT)");
    $db->executeStatement('CREATE TABLE client_google (id INTEGER PRIMARY KEY, kind TEXT, subject_id INTEGER, google_sub TEXT)');
    // Without a site module the former sites "shop/b" and "shop/c" are down, so the main site may pick their clients too;
    // #4 and #5 have one email in two of those pools.
    $db->executeStatement("INSERT INTO client VALUES (1, 'one@example.com', '', NULL), (2, 'two@example.com', 'shop/b', 'shop/b'), (4, 'twin@example.com', 'shop/b', 'shop/b'), (5, 'twin@example.com', 'shop/c', 'shop/c')");
    $db->executeStatement("INSERT INTO client_google (kind, subject_id, google_sub) VALUES ('client', 1, 'g1'), ('client', 2, 'g1'), ('client', 2, 'g3'), ('user', 9, 'g2'), ('client', 4, 'g5')");
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di = container();
    $di['em'] = $em;
    $linked = new ReflectionMethod(Google::class, 'linked');
    $login = static fn (string $sub): array|false => ($row = $linked->invoke(null, $di, $sub)) === false ? false : [(string) $row['kind'], (int) $row['subject_id']];

    expect($login('g3'))->toBe(['client', 2])
        ->and($login('g2'))->toBe(['user', 9])
        ->and($login('g4'))->toBeFalse()
        ->and(fn () => $login('g1'))->toThrow(ClientFence\InformationException::class, 'More than one account here matches this Google account')
        // Linked to #4 only, but its email is #5's too: no guess.
        ->and(fn () => $login('g5'))->toThrow(ClientFence\InformationException::class, 'More than one account here matches this Google account');
});

test('with Allow Single Sign-On off the account owner cannot sign in with Google; an authorized user still can', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, status TEXT, allow_sso INTEGER)');
    $db->executeStatement("INSERT INTO client VALUES (1, 'active', 1), (2, 'active', 0)");
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di = container();
    $di['em'] = $em;
    $usable = new ReflectionMethod(Google::class, 'checkUsable');
    $sso = new ReflectionMethod(Google::class, 'ssoOff');

    expect(fn () => $usable->invoke(null, $di, 'client', 1))->not->toThrow(ClientFence\InformationException::class)
        ->and(fn () => $usable->invoke(null, $di, 'client', 2))->toThrow(ClientFence\InformationException::class, 'Google sign-in is off for this account')
        ->and($sso->invoke(null, $di, 'user', 2))->toBeFalse();
});

test('Google session recovery uses an opaque callback token bound to state and browser cookie once', function (): void {
    $di = container();
    $di['dbal']->shouldReceive('getDatabasePlatform')->andReturn(new Doctrine\DBAL\Platforms\MariaDBPlatform());
    $di['dbal']->shouldReceive('fetchOne')->times(3)->with('SELECT GET_LOCK(?, ?)', Mockery::on(fn ($args) => strlen($args[0]) <= 64))->andReturn(1);
    $di['dbal']->shouldReceive('fetchOne')->times(3)->with('SELECT RELEASE_LOCK(?)', Mockery::any())->andReturn(1);
    $di['cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();
    $state = str_repeat('a', 64);
    $key = (new ReflectionMethod(Google::class, 'cacheKey'))->invoke(null, $state);
    $item = $di['cache']->getItem($key);
    $item->set(['session' => 'original-browser-session', 'bind' => hash('sha256', 'browser-cookie')])->expiresAfter(300);
    $di['cache']->save($item);
    $url = Mockery::mock(ClientFence\Url::class);
    $url->shouldReceive('link')->andReturnUsing(fn ($path, $query) => '/' . $path . '?' . http_build_query($query));
    $di['url'] = $url;
    $next = Google::restoreUrl($di, ['state' => $state, 'code' => 'authorization-code'], 'browser-cookie');
    parse_str(parse_url($next, PHP_URL_QUERY), $query);
    expect($next)->not->toContain('original-browser-session')
        ->and($query['restore_token'])->toMatch('/^[a-f0-9]{64}$/')
        ->and(Google::consumeRestoreToken($di, $query, 'another-cookie'))->toBeNull()
        ->and(Google::consumeRestoreToken($di, $query, 'browser-cookie'))->toBe('original-browser-session')
        ->and(Google::consumeRestoreToken($di, $query, 'browser-cookie'))->toBeNull();
});

/** Google sign-up on this site, with the marketing question on or off: [$di, the database, the session's values]. */
function googleSignupWorld(string $ask): array
{
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, pass TEXT, email_approved INTEGER)');
    $db->executeStatement('CREATE TABLE client_google (id INTEGER PRIMARY KEY, kind TEXT, subject_id INTEGER, google_sub TEXT, email TEXT, created_at TEXT, last_used_at TEXT)');
    $db->executeStatement('CREATE TABLE client_google_signup (client_id INTEGER PRIMARY KEY, terms_url TEXT, privacy_url TEXT, ip TEXT, accepted_at TEXT)');
    $db->executeStatement('CREATE TABLE client_google_password (client_id INTEGER PRIMARY KEY, pass_check TEXT, created_at TEXT)');
    $db->executeStatement('CREATE TABLE client_marketing_optout (client_id INTEGER PRIMARY KEY, source TEXT, opted_out_at TEXT)');
    $db->insert('client', ['id' => 7, 'pass' => 'random']);
    $client = Tests\Helpers\createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => 7]);
    $values = new ArrayObject();
    $session = Mockery::mock(ClientFence\Session::class)->shouldIgnoreMissing();
    $session->allows('getId')->andReturn('session');
    $session->allows('get')->andReturnUsing(static fn (string $key): mixed => $values[$key] ?? null);
    $session->allows('set')->andReturnUsing(static function (string $key, mixed $value) use ($values): void {
        $values[$key] = $value;
    });
    $session->allows('delete')->andReturnUsing(static function (string $key) use ($values): void {
        unset($values[$key]);
    });
    $url = Mockery::mock(ClientFence\Url::class);
    $url->allows('link')->andReturnUsing(static fn (string $path): string => 'https://shop.example/' . $path);
    $service = Mockery::mock(Service::class);
    $service->allows('guestCreateClient')->andReturnUsing(static function (array $data, array $extra) use ($client, $values): object {
        $values['answers'] = $extra;

        return $client;
    });
    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($db);
    $di['session'] = $session;
    $di['url'] = $url;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();
    $di['cookie_queue'] = Mockery::mock()->shouldIgnoreMissing();
    $di['rate_limiter'] = Mockery::mock()->shouldIgnoreMissing();
    $di['events_manager'] = Mockery::mock()->shouldIgnoreMissing();
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['client' => $service]));
    $di['mod_config'] = $di->protect(static fn (string $name): array => $name === 'client' ? ['google_signin' => '1', 'google_client_id' => 'id', 'google_client_secret' => 'secret',
        'google_terms_url' => 'https://shop.example/tos', 'google_privacy_url' => 'https://shop.example/privacy', 'marketing_optout' => '1', 'marketing_optout_signup' => $ask] : []);

    return [$di, $db, $values];
}

test('cancelling Google sign-in carries the guest cart to the new session', function (): void {
    [$di, , $values] = googleSignupWorld('0');
    Google::startSignIn($di, []);
    $di['session']->expects('regenerateId')->globally()->ordered();
    $cart = Mockery::mock(ClientFence\Mod\Cart\Service::class);
    $cart->expects('transferFromOtherSession')->with('session')->globally()->ordered()->andReturnTrue();
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['cart' => $cart]));

    expect(Google::callback($di, ['state' => $values[Google::SESSION]['state'], 'error' => 'access_denied'], '192.0.2.1'))->toBe('login');
});

test('Google sign-up takes the answer of the sign-up form along; without one the profile page asks, once', function (string $ask, array $query, array $answers, array $asked): void {
    [$di, $db, $values] = googleSignupWorld($ask);
    Google::startSignIn($di, $query);
    expect($values[Google::SESSION]['extra'])->toBe($answers);

    $claims = ['sub' => 's', 'email' => 'new@example.com', 'given_name' => 'New', 'family_name' => 'Client', 'name' => 'New Client'];
    (new ReflectionMethod(Google::class, 'createAccount'))->invoke(null, $di, $claims, '192.0.2.1', $values[Google::SESSION]['extra']);
    expect($values['answers'])->toBe($answers)->and(array_column(Google::missingFields($di, 7), 'name'))->toBe($asked);
    if ($asked !== []) {
        Google::saveProfile($di, 7, ['marketing_optout' => '1']);
        expect(Google::missingFields($di, 7))->toBe([])->and($db->fetchAllKeyValue('SELECT client_id, source FROM client_marketing_optout'))->toBe([7 => 'signup']);
    }
})->with([
    'ticked on the form' => ['1', ['from' => 'signup', 'marketing_optout' => '1'], ['marketing_optout' => '1'], []],
    'not ticked on the form' => ['1', ['from' => 'signup', 'marketing_optout' => '0'], ['marketing_optout' => '0'], []],
    'from the sign-in page' => ['1', [], [], ['marketing_optout']],
    'the settings do not ask' => ['0', [], [], []],
]);

test('a new Google client who leaves the box alone gets marketing email and is not asked again', function (): void {
    [$di, $db, $values] = googleSignupWorld('1');
    $db->insert('client_google_signup', ['client_id' => 7]);
    $values['clientfence_google_ask_marketing'] = 7;
    Google::saveProfile($di, 7, []);

    expect(Google::missingFields($di, 7))->toBe([])->and($db->fetchOne('SELECT COUNT(*) FROM client_marketing_optout'))->toEqual(0);
});

test('authorized-user password and token consumption roll back together on a storage failure', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client_user (id INTEGER PRIMARY KEY, status TEXT, pass TEXT, session_version INTEGER, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE client_user_password_reset (user_id INTEGER, token_hash TEXT, expires_at TEXT)');
    $db->insert('client_user', ['id' => 1, 'status' => 'active', 'pass' => 'old', 'session_version' => 0]);
    $token = str_repeat('a', 64);
    $db->insert('client_user_password_reset', ['user_id' => 1, 'token_hash' => hash('sha256', $token), 'expires_at' => date('Y-m-d H:i:s', time() + 300)]);
    $db->executeStatement("CREATE TRIGGER fail_reset_delete BEFORE DELETE ON client_user_password_reset BEGIN SELECT RAISE(ABORT, 'test storage failure'); END");
    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($db);
    $di['password'] = Mockery::mock(ClientFence\PasswordManager::class);
    $di['password']->shouldReceive('hashIt')->andReturn('new');
    expect(fn () => Users::resetPassword($di, $token, 'NewPassword123!', 'NewPassword123!', '127.0.0.1'))->toThrow(Exception::class, 'test storage failure');
    expect($db->fetchOne('SELECT pass FROM client_user'))->toBe('old')
        ->and((int) $db->fetchOne('SELECT COUNT(*) FROM client_user_password_reset'))->toBe(1);
});

test('authorized-user reset and invitation emails go out in the user\'s language, else the account\'s', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, email TEXT, first_name TEXT, last_name TEXT, company TEXT, lang TEXT)');
    $db->executeStatement('CREATE TABLE client_user (id INTEGER PRIMARY KEY, email TEXT, first_name TEXT, last_name TEXT, lang TEXT, status TEXT, own_client_id INTEGER)');
    $db->executeStatement('CREATE TABLE client_user_account (id INTEGER PRIMARY KEY, user_id INTEGER, client_id INTEGER)');
    $db->executeStatement('CREATE TABLE client_user_password_reset (token_hash TEXT, user_id INTEGER, created_at TEXT, expires_at TEXT)');
    $db->executeStatement('CREATE TABLE client_user_invite (id INTEGER PRIMARY KEY, client_id INTEGER, email TEXT, permissions TEXT, token_hash TEXT, created_at TEXT, expires_at TEXT)');
    $db->executeStatement('CREATE TABLE client_user_invite_log (client_id INTEGER, sent_at TEXT)');
    $db->executeStatement("INSERT INTO client VALUES (1, 'one@example.com', 'One', '', '', 'de_DE'), (2, 'two@example.com', 'Two', '', '', 'fr_FR')");
    $db->executeStatement("INSERT INTO client_user VALUES (1, 'ann@example.com', 'Ann', '', NULL, 'active', NULL), (2, 'bob@example.com', 'Bob', '', 'it_IT', 'active', NULL)");
    $db->executeStatement('INSERT INTO client_user_account VALUES (1, 1, 1), (2, 1, 2), (3, 2, 2)');
    $sent = [];
    $email = Mockery::mock(ClientFence\Mod\Email\Service::class);
    $email->shouldReceive('sendTemplate')->andReturnUsing(function (array $data) use (&$sent): bool {
        $sent[] = [$data['to'], $data['to_lang']];

        return true;
    });
    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($db);
    $di['mod_service'] = $di->protect(fn (string $name): object => $name === 'email' ? $email : Mockery::mock()->shouldIgnoreMissing());
    // The app logger takes printf-style arguments (the container's PSR logger does not).
    $di['logger'] = new class {
        public function setChannel(string $channel): static
        {
            return $this;
        }

        public function __call(string $name, array $arguments): void
        {
        }
    };

    Users::requestReset($di, 'ann@example.com');
    Users::requestReset($di, 'bob@example.com');
    Users::staffSendReset($di, 1, 2, 9);
    Users::invite($di, 1, 'new@example.com', []);
    Users::invite($di, 1, 'bob@example.com', []);

    expect($sent)->toBe([
        ['ann@example.com', 'de_DE'], // no language: the first account's
        ['bob@example.com', 'it_IT'],
        ['ann@example.com', 'fr_FR'], // staff send it from the second account
        ['new@example.com', 'de_DE'],
        ['bob@example.com', 'it_IT'],
    ]);
});
