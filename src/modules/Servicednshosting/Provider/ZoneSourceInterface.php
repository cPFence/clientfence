<?php

declare(strict_types=1);

namespace ClientFence\Mod\Servicednshosting\Provider;

interface ZoneSourceInterface
{
    /**
     * List zones visible to the plain provider settings, optionally matching an exact name.
     * The zone ID is the one accepted by the DNS provider.
     *
     * @return list<array{id: string, name: string, nameservers: list<string>, account: string}>
     */
    public function zones(string $provider, array $config, ?string $name = null): array;

    /**
     * Accounts available with the plain provider settings, empty when there is no account choice.
     *
     * @return array<int|string, string>
     */
    public function accounts(string $provider, array $config): array;
}
