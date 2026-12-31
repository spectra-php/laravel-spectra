<?php

declare(strict_types=1);

namespace Spectra\Support\Query;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Query builder of the models with a `provider` and a `model` column.
 *
 * These two filters live here and not on the model as scopes: a #[Scope]
 * method named after a column would be read as a relation when that column
 * isn't loaded.
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
class ProviderModelBuilder extends Builder
{
    /**
     * Limit the query to one provider's rows.
     */
    public function provider(string $provider): static
    {
        return $this->where('provider', $provider);
    }

    /**
     * Limit the query to one model's rows.
     */
    public function model(string $model): static
    {
        return $this->where('model', $model);
    }
}
