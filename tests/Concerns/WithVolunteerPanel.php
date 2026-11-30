<?php

declare(strict_types=1);

namespace Asignua\FilamentChat\Tests\Concerns;

use Workbench\App\Providers\VolunteerPanelProvider;

/**
 * A second chat panel next to `admin`: `volunteer` (`/volunteer`), whose chat is at `/volunteer/talk`, offers only
 * people whose name starts with "Vol" and has no references.
 */
trait WithVolunteerPanel
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), VolunteerPanelProvider::class];
    }
}
