<?php

declare(strict_types=1);

namespace Spectra\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spectra\Database\Factories\SpectraDashboardFactory;
use Spectra\Enums\DashboardPeriod;
use Spectra\Enums\DashboardSection;
use Spectra\Support\Value;

/**
 * A read-only page an admin designs for someone outside the dashboard: the
 * widgets and pages it shows, and the one trackable it shows them for.
 *
 * @property string $id
 * @property string $name
 * @property string $trackable_type
 * @property string $trackable_id
 * @property list<array{type: string, size: string}> $widgets
 * @property string $default_period
 * @property list<string>|null $sections
 * @property bool $show_messages
 * @property bool $is_active
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
#[Guarded(['id'])]
#[UseFactory(factoryClass: SpectraDashboardFactory::class)]
class SpectraDashboard extends Model
{
    /** @use HasFactory<SpectraDashboardFactory> */
    use HasFactory;

    use HasUuids;

    protected $attributes = [
        'default_period' => DashboardPeriod::Month->value,
        'show_messages' => false,
        'is_active' => true,
    ];

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'widgets' => 'array',
            'sections' => 'array',
            'show_messages' => 'boolean',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Get the database connection Spectra's tables live on.
     */
    public function getConnectionName(): ?string
    {
        return Value::stringOrNull(config('spectra.storage.connection')) ?? parent::getConnectionName();
    }

    /**
     * Get the URL to give the people who see this dashboard.
     */
    public function url(): string
    {
        return route('spectra.dashboards.show', ['id' => $this->id]);
    }

    /**
     * Determine whether the dashboard links to a section.
     */
    public function hasSection(DashboardSection $section): bool
    {
        return in_array($section->value, $this->sections ?? [], strict: true);
    }

    /**
     * Determine whether viewers see costs: the Costs page is the one switch for
     * them, on its own page and across the dashboard's widgets and other pages.
     */
    public function showsCosts(): bool
    {
        return $this->hasSection(DashboardSection::Costs);
    }

    /**
     * Get the sections the dashboard links to, in the header's order.
     *
     * @return list<string>
     */
    public function enabledSections(): array
    {
        return array_values(array_map(
            fn (DashboardSection $section): string => $section->value,
            array_filter(DashboardSection::cases(), $this->hasSection(...)),
        ));
    }

    /**
     * Determine whether this dashboard may show the given trackable's data.
     */
    public function isFor(Model $trackable): bool
    {
        return $trackable->getMorphClass() === $this->trackable_type
            && Value::string($trackable->getKey()) === $this->trackable_id;
    }
}
