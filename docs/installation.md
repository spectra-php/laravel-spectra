<a href="https://mayahi.net/services" target="_blank" rel="noopener"><img src="/images/hire-me.svg" alt="Hire me: I'm available for consulting and development work" style="width: 100%; margin-bottom: 24px;" /></a>

# Installation

<a name="requirements"></a>
## Requirements

- PHP 8.3 or higher
- Laravel 13.5 or higher
- MySQL 8.0+ or PostgreSQL 13+

<a name="install-the-package"></a>
## Install the Package

Install Spectra with Composer:

```shell
composer require spectra-php/laravel-spectra
```

::: tip TTS requirement
If you use Text-to-Speech (TTS) models, install `james-heinrich/getid3` as well. Spectra uses it to read the audio duration from binary TTS responses, for duration-based metrics and costs.

```shell
composer require james-heinrich/getid3
```
:::

::: tip Upgrading from an earlier version?
Read the [Upgrade Guide](/upgrade). Spectra 5 needs Laravel 13.5 and PHP 8.3, and has no migration of its own. Coming from 3.x or earlier, also run `php artisan spectra:install` once.
:::

Then publish Spectra's assets and run the database migrations with the `spectra:install` Artisan command:

```shell
php artisan spectra:install
```

The installer publishes the configuration file to `config/spectra.php` and the schema migrations to `database/migrations/`, then asks whether to run the migrations.

Run it again after each upgrade to publish the new version's migrations, or let `composer update` do it with [a Composer script](/commands#spectra-install-composer).

To run each step yourself instead of using the interactive installer:

```shell
php artisan vendor:publish --tag=spectra-config
php artisan vendor:publish --tag=spectra-migrations
php artisan migrate
```

<a name="configuration"></a>
## Configuration

Spectra's configuration file is `config/spectra.php`. It controls storage, persistence mode, dashboard options, cost calculation, budget enforcement, and integrations. Each option has a comment that explains it. For the full reference, see [Configuration](/configuration).

The most important setting is the master switch:

```php
'enabled' => env('SPECTRA_ENABLED', true),
```

When it is `false`, Spectra does nothing: no interception, no tracking, no database writes. Use it to turn Spectra off in some environments without removing the package.

<a name="dashboard-authorization"></a>
## Dashboard Authorization

The Spectra dashboard lives at the `/spectra` route. By default, you can only open it in the `local` environment. In other environments, access is controlled by a Laravel gate called `viewSpectra`. Define the gate to decide who can see your Spectra installation:

```php
use Illuminate\Support\Facades\Gate;

// In the boot method of your AppServiceProvider:
Gate::define('viewSpectra', function ($user) {
    return in_array($user->email, [
        'admin@example.com',
    ]);
});
```

The dashboard's [Maintenance screen](/dashboard#maintenance) can delete data and pause recording, and its [Playground](/playground) can spend money, so both need a second gate, `manageSpectra`. It also allows only the `local` environment by default, so allowing `viewSpectra` in production does not let viewers run them. Define it for the people who may:

```php
Gate::define('manageSpectra', function ($user) {
    return $user->is_admin;
});
```

You can also add middleware to the dashboard routes in the configuration file, for example to require authentication:

```php
'dashboard' => [
    'middleware' => ['web', 'auth'],
],
```

Change the dashboard path with the `SPECTRA_PATH` environment variable or the `dashboard.path` option:

```php
'dashboard' => [
    'path' => env('SPECTRA_PATH', 'spectra'),
],
```

<a name="layout-modes"></a>
## Layout Modes

The `dashboard.layout` option controls which model types the dashboard shows. Use it if your application only uses some model types and you want a focused view:

| Layout | Shows |
| --- | --- |
| `full` | All model types with a type distribution chart |
| `text` | Text completions only |
| `embedding` | Embeddings only |
| `image` | Image generation only |
| `video` | Video generation only |
| `audio` | Text-to-speech and speech-to-text only |

<a name="separate-database"></a>
## Separate Database

For high-volume applications, you may want Spectra to use its own database connection. This keeps Spectra's writes out of your application database, so they don't compete with your application queries for connections. [Running at High Volume](/production) covers this and the rest of the production setup. To use a separate connection, set the `storage.connection` option:

```php
// config/spectra.php
'storage' => [
    'connection' => env('SPECTRA_DB_CONNECTION', 'spectra'),
],
```

Then define the corresponding connection in `config/database.php`:

```php
'connections' => [
    'spectra' => [
        'driver' => 'mysql',
        'host' => env('SPECTRA_DB_HOST', '127.0.0.1'),
        'database' => env('SPECTRA_DB_DATABASE', 'spectra'),
        'username' => env('SPECTRA_DB_USERNAME', 'root'),
        'password' => env('SPECTRA_DB_PASSWORD', ''),
        // ...
    ],
],
```

Then run your migrations as usual. Spectra's migrations choose this connection themselves:

```shell
php artisan migrate
```

Don't pass `--database=spectra`: that option moves the whole run, your app's own migrations included, to the Spectra database.
