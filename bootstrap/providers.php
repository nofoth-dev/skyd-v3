<?php

return [
    App\Providers\AppServiceProvider::class,
    // NOTE: TelescopeServiceProvider is intentionally NOT registered here.
    // Telescope is a LOCAL-ONLY dev tool — it is registered conditionally in
    // AppServiceProvider::register() (guarded by env=local + class_exists), so
    // it can never load in production (where the dev package isn't installed).
];
