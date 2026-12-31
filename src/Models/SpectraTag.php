<?php

declare(strict_types=1);

namespace Spectra\Models;

use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spectra\Database\Factories\SpectraTagFactory;
use Spectra\Support\Value;

/**
 * A tag attached to tracked requests (e.g. "feature:search"), used to filter
 * and group usage. Names are unique; the slug is derived from the name.
 *
 * @property string $id
 * @property string $name
 * @property-read string $slug
 * @property-read int|null $requests_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, SpectraRequest> $requests
 */
#[Appends(['slug'])]
#[Fillable(['name'])]
#[WithoutTimestamps]
#[UseFactory(factoryClass: SpectraTagFactory::class)]
class SpectraTag extends Model
{
    /** @use HasFactory<SpectraTagFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * Get the database connection Spectra's tables live on.
     */
    public function getConnectionName(): ?string
    {
        return Value::stringOrNull(config('spectra.storage.connection'));
    }

    /**
     * Get the requests that carry this tag.
     *
     * @return BelongsToMany<SpectraRequest, $this>
     */
    public function requests(): BelongsToMany
    {
        return $this->belongsToMany(
            SpectraRequest::class,
            'spectra_requests_tags',
            'tag_id',
            'request_id'
        );
    }

    /**
     * Get the tag with the given name, creating it when it doesn't exist.
     */
    public static function findOrCreateByName(string $name): self
    {
        return static::query()->firstOrCreate(['name' => $name]);
    }

    /**
     * Get the URL-safe slug derived from the tag's name.
     *
     * @return Attribute<string, never>
     */
    protected function slug(): Attribute
    {
        return Attribute::get(fn (): string => static::slugify($this->name));
    }

    /**
     * Get the URL-safe slug for a tag name.
     */
    public static function slugify(string $name): string
    {
        return Str::slug($name);
    }

    /**
     * Get the tags with the given names, creating any that don't exist.
     *
     * @param  array<string>  $names
     * @return Collection<int, self>
     */
    public static function findOrCreateManyByName(array $names): Collection
    {
        return collect($names)->map(fn ($name): SpectraTag => static::findOrCreateByName($name));
    }
}
