<?php

declare(strict_types=1);

namespace Spectra\Http\Controllers;

use Illuminate\Routing\Attributes\Controllers\Authorize;
use Illuminate\View\View;

/**
 * Serves the dashboard SPA shell for every non-API path. It is not an API
 * controller, so it checks the `viewSpectra` gate itself, the same way
 * BaseApiController does.
 */
#[Authorize(ability: 'viewSpectra')]
class DashboardController
{
    /**
     * Render the dashboard SPA shell.
     */
    public function __invoke(): View
    {
        return view('spectra::layout');
    }
}
