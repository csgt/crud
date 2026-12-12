<?php
namespace Csgt\Crud;

use Illuminate\Support\ServiceProvider;

class CrudServiceProvider extends ServiceProvider
{

    protected $defer = false;

    public function boot()
    {
        $registrar = new \Csgt\Crud\ResourceRegistrar($this->app['router']);
        $this->app->bind('Illuminate\Routing\ResourceRegistrar', function () use ($registrar) {
            return $registrar;
        });

        $this->loadViewsFrom(__DIR__ . '/resources/views/', 'csgtcrud');
        $this->loadTranslationsFrom(__DIR__ . '/resources/lang/', 'csgtcrud');

        $this->publishes([
            __DIR__ . '/resources/lang/' => $this->app->langPath() . '/vendor/csgtcrud',
        ], 'lang');
    }

    public function register()
    {
        $this->commands([
            Console\MakeCrudCommand::class,
        ]);
    }
}
