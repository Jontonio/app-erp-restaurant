<?php

namespace Tests\Fixtures;

use App\Models\Local;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Trabajo de prueba: anota los locales que ve al ejecutarse en la cola.
 */
class ContarLocales implements ShouldQueue
{
    use Queueable;

    /** @var list<list<string>> */
    public static array $vistos = [];

    public function handle(): void
    {
        self::$vistos[] = Local::pluck('nombre')->all();
    }
}
