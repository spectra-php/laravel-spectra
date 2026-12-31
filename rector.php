<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use RectorLaravel\Set\LaravelSetList;

/*
 * Rector owns the mechanical rewrites, as Pint owns formatting. Run it with
 * `composer refactor`; CI runs `vendor/bin/rector process --dry-run`.
 *
 * Every rule set that applies to a Laravel package is on and no rule is
 * skipped. When a rule would change what the code does, change the code so the
 * rule has nothing to rewrite, and say why there: don't add a withSkip().
 *
 * Two sets are off because they contradict the ones below: LARAVEL_STATIC_TO_INJECTION
 * turns the helpers and facades that LARAVEL_CODE_QUALITY writes into injected
 * services, and LUMEN is for another framework.
 */
return RectorConfig::configure()
    ->withRootFiles()
    ->withPaths([
        __DIR__.'/config',
        __DIR__.'/database',
        __DIR__.'/routes',
        __DIR__.'/src',
        __DIR__.'/tests',
        __DIR__.'/workbench',
    ])
    ->withCache(__DIR__.'/build/rector')
    ->withImportNames(importShortClasses: false, removeUnusedImports: true)
    // The PHP version comes from composer.json, the lowest one the package supports.
    ->withPhpSets()
    ->withAttributesSets(all: true)
    ->withComposerBased(phpunit: true, symfony: true, laravel: true, pest: true)
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
        typeDeclarationDocblocks: true,
        privatization: true,
        namedArgs: true,
        carbon: true,
        rectorPreset: true,
        phpunitCodeQuality: true,
        phpunitNarrowAsserts: true,
        phpunitMockToStub: true,
        symfonyCodeQuality: true,
        laravelCodeQuality: true,
        laravelCollection: true,
        laravelTypeDeclarations: true,
        laravelTesting: true,
    )
    ->withSets([
        LaravelSetList::LARAVEL_ARRAY_STR_FUNCTION_TO_STATIC_CALL,
        LaravelSetList::LARAVEL_ARRAYACCESS_TO_METHOD_CALL,
        LaravelSetList::LARAVEL_CONTAINER_STRING_TO_FULLY_QUALIFIED_NAME,
        LaravelSetList::LARAVEL_ELOQUENT_MAGIC_METHOD_TO_QUERY_BUILDER,
        LaravelSetList::LARAVEL_FACADE_ALIASES_TO_FULL_NAMES,
        LaravelSetList::LARAVEL_FACTORIES,
        LaravelSetList::LARAVEL_IF_HELPERS,
        LaravelSetList::LARAVEL_LEGACY_FACTORIES_TO_CLASSES,
    ]);
