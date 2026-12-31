<?php

namespace App\Services\AppMovil;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Nombre y dirección de un DNI o RUC en el servicio externo de consulta. Solo ahorra escribir: si no
 * responde, el cajero completa los datos a mano.
 */
class ConsultaDocumentos
{
    /** La app espera 10 segundos, y un RUC de persona puede necesitar dos consultas. */
    private const SEGUNDOS = 4;

    private const NO_ENCONTRADO = [404, 502];

    /**
     * @return array{numero: string, nombre: string, direccion: ?string}|null
     */
    public function buscar(string $tipo, string $numero): ?array
    {
        if ($tipo === 'dni') {
            return $this->cliente($numero, $this->nombreDePersona($numero));
        }

        $datos = $this->consultar('ruc', $numero);
        $nombre = $this->texto($datos, ['razon_social', 'razonSocial', 'nombre_o_razon_social', 'nombre'])
            // El RUC de una persona es 10, su DNI y un dígito: su razón social es su nombre.
            ?? (str_starts_with($numero, '10') ? $this->nombreDePersona(substr($numero, 2, 8)) : null);

        return $this->cliente($numero, $nombre, $this->texto($datos, ['direccion', 'domicilio_fiscal', 'direccion_completa']));
    }

    /**
     * Con los apellidos primero, como figura en SUNAT.
     */
    private function nombreDePersona(string $dni): ?string
    {
        $datos = $this->consultar('dni', $dni);
        $partes = array_filter(array_map(fn (string $campo): ?string => $this->texto($datos, [$campo]), ['apellido_paterno', 'apellido_materno', 'nombres']));

        return $partes === [] ? null : implode(' ', $partes);
    }

    /**
     * @return array{numero: string, nombre: string, direccion: ?string}|null
     */
    private function cliente(string $numero, ?string $nombre, ?string $direccion = null): ?array
    {
        return $nombre === null ? null : ['numero' => $numero, 'nombre' => $nombre, 'direccion' => $direccion];
    }

    /**
     * @return array<string, mixed>
     */
    private function consultar(string $tipo, string $numero): array
    {
        $servidor = config('services.consulta_documentos.url');

        if (blank($servidor)) {
            return [];
        }

        try {
            $respuesta = Http::baseUrl($servidor)->acceptJson()->connectTimeout(2)->timeout(self::SEGUNDOS)->get("{$tipo}/{$numero}");
        } catch (ConnectionException) {
            Log::warning("La consulta de {$tipo} no responde.");

            return [];
        }

        if ($respuesta->successful() && $respuesta->json('success') === true) {
            // Los datos pueden venir sueltos o dentro de "data".
            return is_array($respuesta->json('data')) ? $respuesta->json('data') : $respuesta->json();
        }

        if (! in_array($respuesta->status(), self::NO_ENCONTRADO, true)) {
            Log::warning("La consulta de {$tipo} falló.", ['estado' => $respuesta->status(), 'error' => $respuesta->json('error')]);
        }

        return [];
    }

    /**
     * El primero de esos campos que traiga texto.
     *
     * @param  array<string, mixed>  $datos
     * @param  list<string>  $campos
     */
    private function texto(array $datos, array $campos): ?string
    {
        foreach ($campos as $campo) {
            if (is_string($datos[$campo] ?? null) && trim($datos[$campo], " -\t\n\r") !== '') {
                return mb_substr(trim($datos[$campo]), 0, 200);
            }
        }

        return null;
    }
}
