<?php

declare(strict_types=1);

/**
 * CF-474: an account owner's own sign-in as a user of other accounts (Client\Users, the proxy user).
 * Client #1 (ann@a.test) is invited to client #2; client #3 is a third account.
 */

use ClientFence\InformationException;
use ClientFence\Mod\Client\Users;
use ClientFence\Security\AuthenticationRequiredException;

use function Tests\Helpers\container;

/** [$di, $db, the session's values] with clients #1-#3 and a pending invitation of ann@a.test to #2 (token 'a' x 64). */
function ownLoginWorld(): array
{
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE client (id INTEGER PRIMARY KEY, status TEXT, email TEXT, pass TEXT, first_name TEXT, last_name TEXT, company TEXT, lang TEXT)',
        'CREATE TABLE client_user (id INTEGER PRIMARY KEY, email TEXT UNIQUE, first_name TEXT, last_name TEXT, pass TEXT, status TEXT, session_version INTEGER, lang TEXT, last_login_at TEXT, last_ip TEXT, own_client_id INTEGER UNIQUE, created_at TEXT, updated_at TEXT)',
        'CREATE TABLE client_user_account (id INTEGER PRIMARY KEY, user_id INTEGER, client_id INTEGER, owner INTEGER DEFAULT 0, permissions TEXT, last_login_at TEXT, created_at TEXT, updated_at TEXT)',
        'CREATE TABLE client_user_invite (id INTEGER PRIMARY KEY, client_id INTEGER, email TEXT, permissions TEXT, token_hash TEXT, created_at TEXT, expires_at TEXT)',
        'CREATE TABLE client_user_invite_log (client_id INTEGER, sent_at TEXT)',
        'CREATE TABLE client_user_password_reset (token_hash TEXT, user_id INTEGER)',
        'CREATE TABLE support_ticket_author (client_id INTEGER)',
        'CREATE TABLE client_twofactor (id INTEGER PRIMARY KEY, kind TEXT, subject_id INTEGER, secret TEXT)',
        'CREATE TABLE client_passkey (id INTEGER PRIMARY KEY, kind TEXT, subject_id INTEGER, rp_id TEXT)',
        'CREATE TABLE client_group_members (client_id INTEGER, client_group_id INTEGER)',
        'CREATE TABLE mod_clientfence_state (name TEXT PRIMARY KEY, value TEXT, updated_at TEXT)',
    ] as $sql) {
        $db->executeStatement($sql);
    }
    $db->insert('client', ['id' => 1, 'status' => 'active', 'email' => 'ann@a.test', 'first_name' => 'Ann', 'last_name' => 'A', 'company' => 'Ann Co', 'lang' => 'en_US']);
    $db->insert('client', ['id' => 2, 'status' => 'active', 'email' => 'bob@b.test', 'first_name' => 'Bob', 'last_name' => 'B', 'company' => 'Bob Co', 'lang' => 'en_US']);
    $db->insert('client', ['id' => 3, 'status' => 'active', 'email' => 'cy@c.test', 'first_name' => 'Cy', 'last_name' => 'C', 'company' => 'Cy Co', 'lang' => 'en_US']);
    $db->insert('client_user_invite', ['client_id' => 2, 'email' => 'ann@a.test', 'permissions' => 'tickets', 'token_hash' => hash('sha256', str_repeat('a', 64)), 'created_at' => date('Y-m-d H:i:s'), 'expires_at' => date('Y-m-d H:i:s', time() + 3600)]);

    $di = container();
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class)->shouldIgnoreMissing();
    $em->allows('getConnection')->andReturn($db);
    $di['em'] = $em;
    $di['dbal'] = $db;
    // The client login: ann@a.test signs in to #1 with "right".
    $clients = Mockery::mock(ClientFence\Mod\Client\Service::class);
    $clients->allows('accountForSignIn')->andReturnUsing(fn (string $email): ?int => $db->fetchOne('SELECT id FROM client WHERE email = ?', [$email]) ?: null);
    $clients->allows('authorizeClient')->andReturnUsing(fn (string $email, string $password): ?object => $password === 'right' && ($id = $db->fetchOne('SELECT id FROM client WHERE email = ?', [$email])) !== false
        ? Tests\Helpers\createEntity(ClientFence\Mod\Client\Entity\Client::class, ['id' => (int) $id]) : null);
    // The activity log, read back in `messages`.
    $activity = new class {
        public array $messages = [];

        public function logEvent(array $data): void
        {
            $this->messages[] = $data['message'];
        }
    };
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['client' => $clients, 'activity' => $activity]));
    $password = Mockery::mock();
    $password->allows('hashIt')->andReturn('hash');
    $di['password'] = $password;
    $di['logger'] = new class {
        public function setChannel(string $channel): static
        {
            return $this;
        }

        public function __call(string $name, array $arguments): void
        {
        }
    };
    $state = new ArrayObject();
    $session = Mockery::mock(ClientFence\Session::class)->shouldIgnoreMissing();
    $session->allows('get')->andReturnUsing(fn (string $key): mixed => $state[$key] ?? null);
    $session->allows('set')->andReturnUsing(function (string $key, mixed $value) use ($state): void {
        $state[$key] = $value;
    });
    $session->allows('delete')->andReturnUsing(function (string $key) use ($state): void {
        unset($state[$key]);
    });
    $di['session'] = $session;
    Users::forget();

    return [$di, $db, $state];
}

afterEach(fn () => Users::forget());

test('an account owner accepts an invitation with the account\'s password; the account\'s proxy user gets the access', function (): void {
    [$di, $db] = ownLoginWorld();
    $token = str_repeat('a', 64);

    // The page asks for the password, as for an existing user (it used to say the email was taken).
    expect(Users::inviteView($di, $token))->toMatchArray(['existing' => true])
        ->and(fn () => Users::acceptInvite($di, $token, ['password' => 'wrong'], '192.0.2.1'))->toThrow(InformationException::class, 'Please check your login details.')
        ->and($db->fetchOne('SELECT COUNT(*) FROM client_user'))->toBe(0);

    $user = Users::acceptInvite($di, $token, ['password' => 'right'], '192.0.2.1');
    $proxy = $db->fetchAssociative('SELECT id, email, own_client_id FROM client_user');

    expect($user)->toMatchArray(['user_id' => (int) $proxy['id'], 'client_id' => 2, 'own' => 1])
        ->and($proxy)->toMatchArray(['email' => 'owner-1@clientfence.invalid', 'own_client_id' => 1])
        ->and($db->fetchAllAssociative('SELECT user_id, client_id, permissions FROM client_user_account'))->toBe([['user_id' => (int) $proxy['id'], 'client_id' => 2, 'permissions' => 'tickets']])
        ->and($db->fetchOne('SELECT COUNT(*) FROM client_user_invite'))->toBe(0)
        // B's Users page shows the owner's email, and a second invitation to it is refused.
        ->and(array_column(Users::listFor($di, 2), 'email'))->toBe(['ann@a.test'])
        ->and(fn () => Users::invite($di, 2, 'ann@a.test', []))->toThrow(InformationException::class, 'This user already has access to the account.');

    // A second account's invitation uses the same proxy user.
    $db->insert('client_user_invite', ['client_id' => 3, 'email' => 'ann@a.test', 'permissions' => '', 'token_hash' => hash('sha256', str_repeat('b', 64)), 'created_at' => date('Y-m-d H:i:s'), 'expires_at' => date('Y-m-d H:i:s', time() + 3600)]);
    Users::acceptInvite($di, str_repeat('b', 64), ['password' => 'right'], '192.0.2.1');

    expect($db->fetchOne('SELECT COUNT(*) FROM client_user'))->toBe(1)
        ->and($db->fetchFirstColumn('SELECT client_id FROM client_user_account ORDER BY client_id'))->toBe([2, 3]);
});

test('accepting with the account\'s password signs nobody in: the owner then signs in as the account, with all its checks', function (): void {
    [$di, $db, $state] = ownLoginWorld();
    $db->insert('client_twofactor', ['kind' => 'client', 'subject_id' => 1, 'secret' => 'x']);
    $guest = new ClientFence\Mod\Client\Api\Guest();
    $guest->setDi($di);
    $guest->setIp('192.0.2.1');

    // The invitation page sends the owner to the sign-in page (Users::inviteView() own_login).
    expect(Users::inviteView($di, str_repeat('a', 64)))->toMatchArray(['existing' => true, 'own_login' => true])
        ->and($guest->user_invite_accept(['token' => str_repeat('a', 64), 'password' => 'right']))->toBeTrue()
        ->and($state->getArrayCopy())->toBe([])
        ->and($db->fetchOne('SELECT COUNT(*) FROM client_user_account WHERE client_id = 2'))->toBe(1);
});

test('the owner switches to the account as its user, with its permissions, and back to the own account with every right', function (): void {
    [$di, $db, $state] = ownLoginWorld();
    Users::acceptInvite($di, str_repeat('a', 64), ['password' => 'right'], '192.0.2.1');
    $state['client_id'] = 1;
    $client2 = new Model_Client();
    $client2->loadBean(new Tests\Helpers\DummyBean());
    $client2->id = 2;

    expect(array_column(Users::ownAccounts($di), 'id'))->toBe([1, 2]);

    Users::switchTo($di, 2);
    $context = Users::context($di);

    expect($state['client_id'])->toBe(2)
        ->and($context)->toMatchArray(['client_id' => 2, 'own' => 1, 'owner' => false, 'permissions' => ['tickets'], 'email' => 'ann@a.test'])
        ->and(Users::checkCall($di, $client2, 'support', 'ticket_get_list'))->toBeNull()
        ->and(fn () => Users::checkCall($di, $client2, 'invoice', 'get_list'))->toThrow(InformationException::class, 'Ask the account owner for access.')
        ->and(Users::sessionView($di))->toMatchArray(['own' => 1])
        ->and(array_column(Users::sessionView($di)['accounts'], 'id'))->toBe([1, 2])
        // Two-factor, passkeys and Google are the own account's sign-in.
        ->and(ClientFence\Mod\Client\TwoFactor::subject($di, 2))->toBe(['client', 1]);

    Users::switchTo($di, 1);

    expect($state['client_id'])->toBe(1)
        ->and(isset($state[Users::SESSION]))->toBeFalse()
        ->and(Users::context($di))->toBeNull();
});

test('an owner whose sign-in was added to no other account cannot switch', function (): void {
    [$di, , $state] = ownLoginWorld();
    $state['client_id'] = 1;

    expect(Users::ownAccounts($di))->toBe([])
        ->and(fn () => Users::switchTo($di, 2))->toThrow(InformationException::class, 'Only authorized users can switch accounts.');
});

test('a sign-out everywhere of the account (a password change) also ends its sign-in in the other accounts', function (): void {
    [$di, $db, $state] = ownLoginWorld();
    $db->executeStatement('CREATE TABLE session (id TEXT, content TEXT)');
    Users::acceptInvite($di, str_repeat('a', 64), ['password' => 'right'], '192.0.2.1');
    $state['client_id'] = 1;
    Users::switchTo($di, 2);
    Users::forget();
    $profile = new ClientFence\Mod\Profile\Service();
    $profile->setDi($di);

    $profile->invalidateSessions('client', 1);

    expect(fn () => Users::context($di))->toThrow(AuthenticationRequiredException::class);
});

test('a deleted account takes its proxy user and its access with it', function (): void {
    [$di, $db] = ownLoginWorld();
    Users::acceptInvite($di, str_repeat('a', 64), ['password' => 'right'], '192.0.2.1');

    Users::clientDeleted($di, 1);

    expect($db->fetchOne('SELECT COUNT(*) FROM client_user'))->toBe(0)
        ->and($db->fetchOne('SELECT COUNT(*) FROM client_user_account'))->toBe(0);
});

test('staff cannot add a client account\'s own email as a user: its owner accepts an invitation instead', function (): void {
    [$di, $db] = ownLoginWorld();

    expect(fn () => Users::add($di, 3, ['email' => 'ann@a.test', 'permissions' => ['invoices']]))->toThrow(InformationException::class, 'A client account already signs in with this email.')
        ->and(fn () => Users::add($di, 1, ['email' => 'ann@a.test']))->toThrow(InformationException::class, 'This is the account\'s own email.')
        ->and($db->fetchOne('SELECT COUNT(*) FROM client_user'))->toBe(0);
});

test('staff adding a new email with full access keeps the full-access flag', function (): void {
    [$di, $db] = ownLoginWorld();
    $validator = Mockery::mock();
    $validator->allows('isPasswordStrong')->andReturnTrue();
    $di['validator'] = $validator;

    Users::add($di, 3, ['email' => 'new@x.test', 'password' => 'Strong-pass-1', 'owner' => 1]);

    expect((int) $db->fetchOne('SELECT a.owner FROM client_user_account a JOIN client_user u ON u.id = a.user_id WHERE u.email = ?', ['new@x.test']))->toBe(1);
});

test('the proxy user\'s placeholder email never signs in', function (): void {
    [$di, $db] = ownLoginWorld();
    Users::acceptInvite($di, str_repeat('a', 64), ['password' => 'right'], '192.0.2.1');
    $password = Mockery::mock();
    $password->allows('verify')->andReturnUsing(fn (string $plain, string $hash): bool => password_verify($plain, $hash));
    $password->allows('dummyVerify');
    $di['password'] = $password;

    // Even a known password never opens the stand-in: sign-in skips it.
    $db->executeStatement('UPDATE client_user SET pass = ? WHERE own_client_id = 1', [password_hash('known', PASSWORD_DEFAULT)]);

    expect(Users::authorize($di, 'owner-1@clientfence.invalid', ''))->toBeNull()
        ->and(Users::authorize($di, 'owner-1@clientfence.invalid', 'right'))->toBeNull()
        ->and(Users::authorize($di, 'owner-1@clientfence.invalid', 'known'))->toBeNull();
});

test('an affiliate never earns on an account its owner is a user of, nor the other way round', function (): void {
    [, $db] = ownLoginWorld();
    $db->insert('client_user', ['id' => 5, 'email' => 'owner-1@clientfence.invalid', 'own_client_id' => 1]);
    $db->insert('client_user_account', ['user_id' => 5, 'client_id' => 2]);

    expect(ClientFence\Mod\Client\Affiliates\Link::related($db, 1, 2))->toBeTrue()
        ->and(ClientFence\Mod\Client\Affiliates\Link::related($db, 2, 1))->toBeTrue()
        ->and(ClientFence\Mod\Client\Affiliates\Link::related($db, 1, 3))->toBeFalse();
});

test('an owner whose required second factor is a passkey gets the owner\'s session back only from a passkey sign-in', function (): void {
    [$di, $db, $state] = ownLoginWorld();
    // Two-factor is required of account #1's group only; #1's owner has a passkey and no authenticator app.
    $db->insert('mod_clientfence_state', ['name' => ClientFence\Mod\Clientfence\SignInSecurity::STATE, 'value' => json_encode(['twofactor' => 'groups', 'twofactor_groups' => [5], 'passkeys' => 'clients']), 'updated_at' => '2026-12-13 10:00:00']);
    $db->insert('client_group_members', ['client_id' => 1, 'client_group_id' => 5]);
    $db->insert('client_passkey', ['kind' => 'client', 'subject_id' => 1]);
    Users::acceptInvite($di, str_repeat('a', 64), ['password' => 'right'], '192.0.2.1');
    $state['client_id'] = 1;
    Users::switchTo($di, 2);

    expect(fn () => Users::switchTo($di, 1))->toThrow(InformationException::class, 'Please sign in with your passkey.')
        ->and($state['client_id'])->toBe(2);

    // Signed in with the passkey: back to the own account.
    $state[ClientFence\Mod\Client\Passkeys::SIGNED_IN] = 'client:1';
    Users::switchTo($di, 1);

    expect($state['client_id'])->toBe(1);
});

test('the owner\'s other accounts are listed to the owner only, and not once staff switched the access off', function (): void {
    [$di, $db, $state] = ownLoginWorld();
    Users::acceptInvite($di, str_repeat('a', 64), ['password' => 'right'], '192.0.2.1');
    $state['client_id'] = 1;
    Users::switchTo($di, 2);

    // #2's owner is a user of #3; acting in #2, #1's owner (as any user of #2, an owner link too) does not see that.
    $db->insert('client_user_account', ['user_id' => Users::proxyFor($db, 2), 'client_id' => 3, 'permissions' => '']);
    expect(Users::ownAccounts($di))->toBe([]);

    Users::switchTo($di, 1);
    $db->executeStatement("UPDATE client_user SET status = 'disabled'");

    expect(Users::ownAccounts($di))->toBe([]);
});

test('staff cannot email a password reset link to an account owner\'s sign-in; access changes name its real email', function (): void {
    [$di, $db] = ownLoginWorld();
    $user = Users::acceptInvite($di, str_repeat('a', 64), ['password' => 'right'], '192.0.2.1');

    Users::update($di, $user['user_id'], 2, ['permissions' => ['invoices']], 9);

    expect(fn () => Users::staffSendReset($di, $user['user_id'], 2, 9))->toThrow(InformationException::class, 'User not found.')
        ->and(end($di['mod_service']('activity')->messages))->toStartWith('Authorized user ann@a.test: access changed by staff');
});
