<?php

namespace App\Providers;

use App\Console\Commands\AiModelsCommand;
use App\Services\Ai\AiBudget;
use Illuminate\Support\ServiceProvider;

class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/ai.php', 'ai');
        $this->app->scoped(AiBudget::class, fn () => new AiBudget());
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/ai-chat.php'));

        if ($this->app->runningInConsole()) {
            $this->commands([AiModelsCommand::class]);
        }
    }
}