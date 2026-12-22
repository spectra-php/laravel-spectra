<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Spectra\Data\DataTransferObject;
use Spectra\Http\Controllers\Api\BaseApiController;
use Spectra\Support\Dashboards\DashboardViewer;
use Spectra\Support\Query\CostQueryBuilder;
use Spectra\Support\Query\RequestAggregateQuery;
use Spectra\Support\Query\UsageQueryBuilder;
use Spectra\Testing\FakeDashboards;

/**
 * Structural rules for the package source: readonly DTOs, invokable actions
 * and controllers, the gate checks no endpoint may miss, interfaces for
 * contracts, and no debug or env() calls.
 */
arch('data transfer objects are readonly and share a base class')
    ->expect('Spectra\Data')
    ->toBeReadonly()
    ->toExtend(DataTransferObject::class);

arch('response DTOs are named as responses')
    ->expect('Spectra\Data\Responses')
    ->toHaveSuffix('Response');

arch('enums are backed by strings')
    ->expect('Spectra\Enums')
    ->toBeStringBackedEnums();

arch('models extend eloquent model')
    ->expect('Spectra\Models')
    ->toExtend(Model::class);

arch('actions are invokable')
    ->expect('Spectra\Actions')
    ->toHaveMethod('__invoke');

arch('actions leave the HTTP answer to the controller')
    ->expect(['abort', 'abort_if', 'abort_unless'])
    ->not->toBeUsedIn('Spectra\Actions');

arch('dashboard API controllers extend the controller that checks the viewSpectra gate')
    ->expect('Spectra\Http\Controllers\Api')
    ->toExtend(BaseApiController::class);

arch('controllers handle one endpoint each')
    ->expect('Spectra\Http\Controllers')
    ->not->toHavePublicMethodsBesides(['__construct', '__invoke']);

arch('controllers are invokable')
    ->expect('Spectra\Http\Controllers')
    ->toBeInvokable()
    ->ignoring(BaseApiController::class);

arch('shared dashboard controllers check their viewer')
    ->expect('Spectra\Http\Controllers\Dashboards')
    ->toUse(DashboardViewer::class);

arch('contracts are interfaces')
    ->expect('Spectra\Contracts')
    ->toBeInterfaces();

arch('no debugging statements in source code')
    ->expect(['dd', 'dump', 'ray', 'var_dump', 'print_r'])
    ->not->toBeUsed();

arch('environment variables are read in the config file only')
    ->expect('env')
    ->not->toBeUsed();

arch('shared dashboards share no code with the main dashboard')
    ->expect(['Spectra\Actions\Dashboards', 'Spectra\Http\Controllers\Dashboards', 'Spectra\Support\Dashboards', FakeDashboards::class])
    ->not->toUse([
        'Spectra\Http\Controllers\Api',
        'Spectra\Actions\Annotations',
        'Spectra\Actions\Config',
        'Spectra\Actions\Conversations',
        'Spectra\Actions\Costs',
        'Spectra\Actions\Errors',
        'Spectra\Actions\Evaluations',
        'Spectra\Actions\Maintenance',
        'Spectra\Actions\Media',
        'Spectra\Actions\Playground',
        'Spectra\Actions\Pricing',
        'Spectra\Actions\Prompts',
        'Spectra\Actions\Requests',
        'Spectra\Actions\Scores',
        'Spectra\Actions\Stats',
        'Spectra\Actions\Tags',
        'Spectra\Actions\Traces',
        'Spectra\Actions\Trackables',
        RequestAggregateQuery::class,
        CostQueryBuilder::class,
        UsageQueryBuilder::class,
    ]);
