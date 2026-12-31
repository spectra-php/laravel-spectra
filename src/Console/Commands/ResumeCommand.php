<?php

declare(strict_types=1);

namespace Spectra\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Spectra\Support\Tracking\RecordingSwitch;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Resumes recording after spectra:pause or a pause from the dashboard.
 */
#[AsCommand(name: 'spectra:resume')]
#[Description(description: 'Resume recording AI requests')]
#[Signature(signature: 'spectra:resume')]
class ResumeCommand extends Command
{
    /**
     * Resume recording.
     */
    public function handle(): int
    {
        RecordingSwitch::resume();

        $this->info('Spectra recording resumed.');

        return self::SUCCESS;
    }
}
