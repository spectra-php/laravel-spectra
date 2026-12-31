<?php

declare(strict_types=1);

namespace Workbench\App\Pricing\Feeds;

/**
 * One provider's feed rows compared with its catalog.
 */
final readonly class ProviderSync
{
    /**
     * Create a new provider sync result.
     *
     * @param  int  $rows  The rows the feed has for the provider.
     * @param  int  $declined  The changes left out because they were declined.
     * @param  list<string>  $usedDeclines  The keys of the declined entries that left them out.
     */
    public function __construct(
        public string $provider,
        public int $rows,
        public int $declined,
        public array $usedDeclines,
        public FeedPrices $result,
    ) {}
}
