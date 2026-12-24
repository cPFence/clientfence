<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling.
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Twig\Markdown;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\DefaultAttributes\DefaultAttributesExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use Twig\Extra\Markdown\MarkdownInterface;

class ClientFenceMarkdown implements MarkdownInterface
{
    // ClientFence core patch (CF-358): too many Markdown delimiters can exhaust PHP's memory while CommonMark parses them.
    private const MAX_DELIMITERS = 30_000;

    private readonly MarkdownConverter $converter;

    /**
     * @param bool|null $isAdmin Which theme's Markdown attribute defaults to use. Pass explicitly
     *                           when converting outside of an admin page render (e.g. from an API
     *                           endpoint), where the ADMIN_AREA constant doesn't reflect the caller's
     *                           area. Leave null to fall back to that runtime check.
     * @param bool      $hardBreaks  ClientFence core patch: every single line break shows as a line break (ticket messages, as in WHMCS).
     */
    public function __construct(\Pimple\Container $di, ?bool $isAdmin = null, bool $hardBreaks = false)
    {
        $config = [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 50,
            // ClientFence core patch (CF-790): the missing cells CommonMark adds to a table's short rows, 10,000 by default; past the limit the table ends.
            'table' => ['max_autocompleted_cells' => 500],
        ];
        if ($hardBreaks) {
            $config['renderer'] = ['soft_break' => "<br />\n"];
        }

        $defaultAttributes = $di['mod_service']('theme')->getDefaultMarkdownAttributes($isAdmin) ?? [];
        if (!empty($defaultAttributes)) {
            $config['default_attributes'] = $defaultAttributes;
        }

        $environment = new Environment($config);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new GithubFlavoredMarkdownExtension());
        if (!empty($config['default_attributes'])) {
            $environment->addExtension(new DefaultAttributesExtension());
        }

        $this->converter = new MarkdownConverter($environment);
    }

    public function convert(string $body): string
    {
        $delimiterCount = 0;
        // Line breaks too: each one is a node when hard breaks are on.
        foreach (['[', ']', '*', '_', '~', '`', '\\', "\n"] as $delimiter) {
            $delimiterCount += substr_count($body, $delimiter);
        }
        if ($delimiterCount > self::MAX_DELIMITERS) {
            return nl2br(htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        }

        return $this->converter->convert($body)->getContent();
    }
}
