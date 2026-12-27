<?php

namespace App\Services\Vigilancia;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Avisa las fallas que se repiten en dos revisiones seguidas, las recuerda una vez al
 * día y avisa cuando se resuelven. Un corte de segundos no manda correos.
 */
class AvisarFallas
{
    private const CLAVE = 'vigilancia:fallas';

    private const HORAS_ENTRE_RECORDATORIOS = 24;

    public function __construct(private AvisarSoporte $avisar) {}

    /**
     * @param  list<Revision>  $revisiones
     */
    public function handle(array $revisiones): void
    {
        /** @var array<string, array{nombre: string, avisada: ?int}> $anteriores */
        $anteriores = Cache::get(self::CLAVE, []);
        $actuales = [];
        $lineas = [];

        foreach ($revisiones as $revision) {
            if ($revision->problema === null || ! $revision->avisa) {
                continue;
            }

            $avisada = $anteriores[$revision->clave]['avisada'] ?? null;
            $toca = isset($anteriores[$revision->clave])
                && ($avisada === null || $avisada <= now()->subHours(self::HORAS_ENTRE_RECORDATORIOS)->getTimestamp());

            if ($toca) {
                $lineas[] = "- {$revision->nombre}: {$revision->problema}";
                $avisada = now()->getTimestamp();
            }

            $actuales[$revision->clave] = ['nombre' => $revision->nombre, 'avisada' => $avisada];
        }

        $resueltas = array_filter(array_diff_key($anteriores, $actuales), fn (array $falla): bool => $falla['avisada'] !== null);
        Cache::forever(self::CLAVE, $actuales);

        if ($lineas !== []) {
            $texto = implode("\n", $lineas);
            Log::critical("Vigilancia:\n{$texto}");
            $this->avisar->handle('El sistema necesita atención', "{$texto}\n\nEstado completo: ".route('plataforma.vigilancia'));
        }

        if ($resueltas !== []) {
            $texto = implode("\n", array_map(fn (array $falla): string => "- {$falla['nombre']}", array_values($resueltas)));
            Log::info("Vigilancia, resuelto:\n{$texto}");
            $this->avisar->handle('Problema resuelto', "Volvió a funcionar:\n{$texto}");
        }
    }
}
