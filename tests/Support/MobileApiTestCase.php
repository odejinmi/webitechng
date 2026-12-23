<?php

namespace Tests\Support;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Env;
use Tests\TestCase;

abstract class MobileApiTestCase extends TestCase
{
    private ?string $servicesCache = null;
    private ?string $originalServicesCache = null;

    public function createApplication()
    {
        $app = require __DIR__ . '/../../bootstrap/app.php';
        $this->originalServicesCache = Env::get('APP_SERVICES_CACHE');
        $this->servicesCache = sys_get_temp_dir() . '/webitech-mobile-tests-' . bin2hex(random_bytes(8)) . '.php';
        $app->addAbsoluteCachePathPrefix(substr($this->servicesCache, 0, 3));
        Env::getRepository()->set('APP_SERVICES_CACHE', $this->servicesCache);
        $app->beforeBootstrapping(RegisterProviders::class, function ($app) {
            $app['config']->set('database.default', 'sqlite');
            $app['config']->set('database.connections.sqlite.database', ':memory:');
            // Browser view sharing queries production tables during application boot.
            $app['config']->set('app.providers', array_values(array_filter(
                $app['config']->get('app.providers'), fn ($provider) => $provider !== \App\Providers\AppServiceProvider::class
            )));
        });
        $app->make(Kernel::class)->bootstrap();
        return $app;
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Env::getRepository()->clear('APP_SERVICES_CACHE');
        if ($this->originalServicesCache !== null) {
            Env::getRepository()->set('APP_SERVICES_CACHE', $this->originalServicesCache);
        }
        if ($this->servicesCache && is_file($this->servicesCache)) {
            unlink($this->servicesCache);
        }
    }
}
