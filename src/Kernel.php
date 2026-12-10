<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /** The one zone of every stored, compared and exported time; APP_TIMEZONE only changes how the stats group by week. */
    public const string TIME_ZONE = 'UTC';

    /**
     * Sets the PHP default time zone to UTC before the boot, whatever date.timezone of the PHP that runs the app.
     *
     * @return void
     */
    public function boot(): void
    {
        date_default_timezone_set(self::TIME_ZONE);
        parent::boot();
    }

    /**
     * @return list<string> An array of allowed values for APP_ENV
     */
    private function getAllowedEnvs(): array
    {
        return ['prod', 'dev', 'test'];
    }
}
