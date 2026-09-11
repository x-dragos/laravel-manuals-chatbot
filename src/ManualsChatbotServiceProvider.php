<?php

namespace ManualsChatbot;

use Illuminate\Support\ServiceProvider;
use ManualsChatbot\Console\SyncManuals;
use ManualsChatbot\Contracts\ChatProvider;
use ManualsChatbot\Contracts\EmbeddingProvider;
use ManualsChatbot\Providers\LaravelChatProvider;
use ManualsChatbot\Providers\LaravelEmbeddingProvider;

final class ManualsChatbotServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/manuals-chatbot.php', 'manuals-chatbot');
        $this->app->bind(EmbeddingProvider::class, LaravelEmbeddingProvider::class);
        $this->app->bind(ChatProvider::class, LaravelChatProvider::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->publishes([__DIR__.'/../config/manuals-chatbot.php' => $this->app->configPath('manuals-chatbot.php')], 'manuals-chatbot-config');
        if ($this->app->runningInConsole()) {
            $this->commands([SyncManuals::class]);
        }
    }
}
