<?php

namespace App\Jobs;

use App\Deer\CameraControls;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class RestoreDeerDeterrent implements ShouldQueue
{
    use Queueable;

    public int $tries = 24;

    public int $timeout = 20;

    public int $backoff = 5;

    public function handle(CameraControls $camera): void
    {
        $lock = Cache::lock(CameraControls::CONTROL_LOCK, 30);
        if (! $lock->get()) {
            $this->release(3);

            return;
        }

        try {
            $camera->restoreDeterrentSettings();
        } finally {
            $lock->release();
        }
    }
}
