<?php

declare(strict_types=1);

namespace Spectra\Http\Controllers\Api;

use Illuminate\Routing\Attributes\Controllers\Authorize;

/**
 * Parent of every dashboard API controller. Its attribute denies anyone the
 * `viewSpectra` gate refuses, so no endpoint can forget the check.
 */
#[Authorize(ability: 'viewSpectra')]
abstract class BaseApiController {}
