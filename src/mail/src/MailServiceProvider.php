<?php

declare(strict_types=1);

namespace Hypervel\Mail;

use Hypervel\Support\ServiceProvider;

class MailServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     */
    public function register(): void
    {
        $this->registerHypervelMailer();
        $this->registerMarkdownRenderer();
    }

    /**
     * Register the mailer instance.
     */
    protected function registerHypervelMailer(): void
    {
        $this->app->singleton('mail.manager', fn ($app) => new MailManager($app));

        // Let the manager supply the current mailer after a purge or change of default.
        $this->app->bind('mailer', fn ($app) => $app->make('mail.manager')->mailer());
    }

    /**
     * Register the Markdown renderer instance.
     */
    protected function registerMarkdownRenderer(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../resources/views' => $this->app->resourcePath('views/vendor/mail'),
            ], 'hypervel-mail');
        }

        $this->app->singleton(Markdown::class, function ($app) {
            return new Markdown(
                $app->make('view'),
                $app->make('config')->array('mail.markdown', []),
            );
        });
    }
}
