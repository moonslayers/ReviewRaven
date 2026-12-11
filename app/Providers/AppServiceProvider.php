<?php

namespace App\Providers;

use App\Models\AgentSetting;
use App\Models\AiProvider;
use App\Models\GithubConnection;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewRun;
use App\Policies\AgentSettingPolicy;
use App\Policies\AiProviderPolicy;
use App\Policies\GithubConnectionPolicy;
use App\Policies\PullRequestPolicy;
use App\Policies\RepositoryPolicy;
use App\Policies\ReviewRunPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        Gate::policy(GithubConnection::class, GithubConnectionPolicy::class);
        Gate::policy(AiProvider::class, AiProviderPolicy::class);
        Gate::policy(Repository::class, RepositoryPolicy::class);
        Gate::policy(PullRequest::class, PullRequestPolicy::class);
        Gate::policy(ReviewRun::class, ReviewRunPolicy::class);
        Gate::policy(AgentSetting::class, AgentSettingPolicy::class);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
