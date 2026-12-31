<?php

declare(strict_types=1);

namespace Spectra\Watchers;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Spectra\Contracts\Watcher;
use Spectra\Support\ProviderRegistry;
use Spectra\Support\Tracking\GuzzleMiddleware;

/**
 * Watcher that provides Spectra-tracked Guzzle handler stacks.
 *
 * Registers a tracked HandlerStack for each configured provider in the
 * container, allowing any Guzzle client to automatically track AI requests.
 *
 * Usage:
 * ```php
 * // Resolve a tracked handler stack for a specific provider
 * $stack = app('spectra.guzzle.handler.openai');
 * $client = new Client(['handler' => $stack]);
 *
 * // Or use the generic stack that auto-detects the provider
 * $stack = app('spectra.guzzle.handler');
 * ```
 */
class GuzzleWatcher implements Watcher
{
    /**
     * Determine if Guzzle is installed.
     */
    public static function isAvailable(): bool
    {
        return class_exists(Client::class)
            && class_exists(HandlerStack::class);
    }

    /**
     * Bind tracked Guzzle handler stacks, one per provider slug plus one that detects the provider.
     */
    public function register(): void
    {
        $registry = resolve(ProviderRegistry::class);

        foreach ($registry->slugs() as $slug) {
            $name = "spectra.guzzle.handler.{$slug}";

            app()->singleton($name, function () use ($slug): HandlerStack {
                $stack = HandlerStack::create();
                $stack->push(GuzzleMiddleware::create($slug), 'spectra');

                return $stack;
            });
        }

        app()->singleton('spectra.guzzle.handler', function (): HandlerStack {
            $stack = HandlerStack::create();
            $stack->push(GuzzleMiddleware::create('auto'), 'spectra');

            return $stack;
        });
    }
}
