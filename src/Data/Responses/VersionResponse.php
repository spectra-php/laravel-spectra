<?php

declare(strict_types=1);

namespace Spectra\Data\Responses;

use Spectra\Data\DataTransferObject;

/**
 * Whether a newer Spectra release is out, for the badge next to the
 * dashboard's logo. The installed version itself reaches the dashboard in
 * window.Spectra, so the logo shows it without waiting for this call.
 */
readonly class VersionResponse extends DataTransferObject
{
    /**
     * Create a new version response instance.
     *
     * @param  string|null  $latest  The newest stable release, or null when Packagist couldn't be reached.
     * @param  bool  $update_available  Whether $latest is newer than the installed version.
     */
    public function __construct(
        public ?string $latest,
        public bool $update_available,
    ) {}
}
