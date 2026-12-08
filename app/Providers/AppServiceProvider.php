<?php

namespace App\Providers;

use App\Services\MediaSync\PhpseclibV4SftpAdapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use League\Flysystem\Filesystem;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Default organization context (null means global/superadmin)
        $this->app->instance('current_organization_id', null);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Storage::extend('sftp', function ($app, array $config) {
            $adapter = new PhpseclibV4SftpAdapter($config);
            $filesystem = new Filesystem($adapter, $config);

            return new FilesystemAdapter($filesystem, $adapter, $config);
        });
    }
}
