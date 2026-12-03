<?php

namespace App\Providers;

use App\Models\Document;
use App\Models\Folder;
use App\Policies\DocumentPolicy;
use App\Policies\FolderPolicy;
use App\Services\FolderPermissionService;
use App\Services\NotificationService;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(FolderPermissionService::class);
        $this->app->singleton(NotificationService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::useBootstrapFive();

        Gate::policy(Folder::class, FolderPolicy::class);
        Gate::policy(Document::class, DocumentPolicy::class);

        Event::listen(RequestHandled::class, function (): void {
            $this->app->make(FolderPermissionService::class)->flushCache();
            $this->app->make(NotificationService::class)->flushCache();
        });
    }
}
