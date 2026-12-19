<?php

declare(strict_types=1);

use ClientFence\InformationException;
use ClientFence\Mod\Clientfence\Commands\ProUpdate;
use ClientFence\Mod\Clientfence\Pro;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Pimple\Container;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;

uses(MockeryPHPUnitIntegration::class);

beforeEach(function (): void {
    $this->pro = Mockery::mock(Pro::class);
    $this->logger = Mockery::mock();
    $this->command = new class($this->pro) extends ProUpdate {
        public bool $root = false;

        public function __construct(private readonly Pro $pro)
        {
            parent::__construct('pro:update');
        }

        protected function pro(): Pro
        {
            return $this->pro;
        }

        protected function isRoot(): bool
        {
            return $this->root;
        }

        protected function holdSignals(bool $hold): bool
        {
            return true;
        }
    };
    $this->command->setDi(new Container(['logger' => $this->logger]));
    $this->command->setHelperSet(new HelperSet(['question' => new QuestionHelper()]));
    $this->tester = new CommandTester($this->command);
});

test('pro:update checks the offer before installing', function (?string $installed, ?string $pending, array $options, int $exit, string $message, int $installs = 0, ?string $answer = null): void {
    $this->pro->shouldReceive('check')->once()->andReturn([
        'reachable' => true,
        'status' => 'Active',
        'available' => ['version' => '2.0.0'],
    ]);
    $this->pro->shouldReceive('activeVersion')->once()->andReturn($installed);
    $this->pro->shouldReceive('pendingVersion')->times($installed === null ? 0 : 1)->andReturn($pending);
    $this->pro->shouldReceive('install')->times($installs)->andReturn(['version' => '2.0.0', 'modules' => ['Foo', 'Bar']]);
    $this->logger->shouldReceive('info')->times($installs)->with('ClientFence: paid modules %s installed', '2.0.0');
    if ($answer !== null) {
        $this->tester->setInputs([$answer]);
    }

    expect($this->tester->execute($options, ['interactive' => $answer !== null]))->toBe($exit)
        ->and($this->tester->getDisplay())->toContain($message)
        ->toContain($installed === null ? 'ClientFence Pro is not installed.' : 'Installed: ClientFence Pro ' . $installed);
})->with([
    'nothing to update' => ['2.0.0', null, [], 0, 'Nothing to update.'],
    'check with an update' => ['1.0.0', '2.0.0', ['--check' => true, '--yes' => true], 1, 'Offered: ClientFence Pro 2.0.0'],
    'update with --yes' => ['1.0.0', '2.0.0', ['--yes' => true], 0, "ClientFence Pro 2.0.0 is installed.\nModules: Foo, Bar", 1],
    'first install with --yes' => [null, null, ['--yes' => true], 0, 'ClientFence Pro 2.0.0 is installed.', 1],
    'non-interactive refusal' => ['1.0.0', '2.0.0', [], 1, 'Add --yes'],
    'confirmation declined' => ['1.0.0', '2.0.0', [], 1, 'Cancelled.', 0, 'n'],
    'confirmation accepted' => ['1.0.0', '2.0.0', [], 0, 'ClientFence Pro 2.0.0 is installed.', 1, 'y'],
]);

test('pro:update reports a failed licence check', function (bool $throws, array $options, int $exit, string $message): void {
    $check = $this->pro->shouldReceive('check')->once();
    if ($throws) {
        $check->andThrow(new InformationException($message));
    } else {
        $check->andReturn(['reachable' => false]);
    }
    $this->pro->shouldReceive('install')->never();

    expect($this->tester->execute($options))->toBe($exit)
        ->and($this->tester->getDisplay())->toContain($message);
})->with([
    'missing key' => [true, [], 1, 'Enter a licence key first.'],
    'missing key with --check' => [true, ['--check' => true], 2, 'Enter a licence key first.'],
    'unreachable server' => [false, ['--check' => true], 2, 'The licence server could not be reached.'],
]);

test('pro:update refuses an inactive licence', function (array $options, int $exit): void {
    $this->pro->shouldReceive('check')->once()->andReturn(['reachable' => true, 'status' => 'Suspended']);
    $this->pro->shouldReceive('install')->never();

    expect($this->tester->execute($options))->toBe($exit)
        ->and($this->tester->getDisplay())->toContain('The licence is Suspended: nothing can be installed.');
})->with([[[], 1], [['--check' => true], 2]]);

test('pro:update refuses root before checking the licence', function (): void {
    $this->command->root = true;
    $this->pro->shouldReceive('check')->never();
    $this->pro->shouldReceive('install')->never();

    expect($this->tester->execute(['--check' => true]))->toBe(1)
        ->and($this->tester->getDisplay())->toContain('Do not run this as root');
});
