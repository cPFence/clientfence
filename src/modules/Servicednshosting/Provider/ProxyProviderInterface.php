<?php

declare(strict_types=1);

namespace ClientFence\Mod\Servicednshosting\Provider;

interface ProxyProviderInterface extends DnsHostingProviderInterface
{
    /**
     * records() includes a boolean proxied only where editable. Adds and edits apply it when supplied.
     *
     * @return list<string> Record types that support proxying.
     */
    public function proxyTypes(): array;
}
