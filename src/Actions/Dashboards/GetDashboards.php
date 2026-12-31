<?php

declare(strict_types=1);

namespace Spectra\Actions\Dashboards;

use Illuminate\Support\Collection;
use Spectra\Data\DashboardSummary;
use Spectra\Models\SpectraDashboard;
use Spectra\Support\Dashboards\DashboardTrackables;

/**
 * The saved shared dashboards for the admin screen, newest first, each with
 * the name of the trackable it is for and the URL to give them.
 */
class GetDashboards
{
    /**
     * Create a new get shared dashboards action instance.
     */
    public function __construct(
        private readonly DashboardTrackables $trackables,
    ) {}

    /**
     * Get every saved shared dashboard.
     *
     * @return Collection<int, DashboardSummary>
     */
    public function __invoke(): Collection
    {
        $dashboards = SpectraDashboard::query()->latest()->get();
        $names = $this->trackableNames($dashboards);

        return $dashboards
            ->map(fn (SpectraDashboard $dashboard): DashboardSummary => new DashboardSummary(
                id: $dashboard->id,
                name: $dashboard->name,
                trackable_type: $dashboard->trackable_type,
                trackable_id: $dashboard->trackable_id,
                trackable_name: $names["{$dashboard->trackable_type}:{$dashboard->trackable_id}"] ?? null,
                widgets: $dashboard->widgets,
                default_period: $dashboard->default_period,
                sections: $dashboard->sections ?? [],
                show_messages: $dashboard->show_messages,
                is_active: $dashboard->is_active,
                url: $dashboard->url(),
            ))
            ->values()
            ->toBase();
    }

    /**
     * Get the names of the trackables the dashboards are for, by `type:id`, in one query per type.
     *
     * @param  Collection<int, SpectraDashboard>  $dashboards
     * @return array<string, string>
     */
    private function trackableNames(Collection $dashboards): array
    {
        $names = [];

        foreach ($dashboards->groupBy('trackable_type') as $type => $ofType) {
            foreach ($this->trackables->findMany((string) $type, $ofType->map(fn (SpectraDashboard $dashboard) => $dashboard->trackable_id)->unique()->values()->all()) as $id => $trackable) {
                if (isset($trackable->name) && is_string($trackable->name)) {
                    $names["{$type}:{$id}"] = $trackable->name;
                }
            }
        }

        return $names;
    }
}
