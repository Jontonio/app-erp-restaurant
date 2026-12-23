<?php

namespace App\Console\Commands;

use App\Models\AdministradorPlataforma;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

#[Signature('plataforma:crear-admin')]
#[Description('Crea un superadministrador de la plataforma')]
class CrearAdministradorPlataforma extends Command
{
    public function handle(): int
    {
        $datos = [
            'name' => $this->ask('Nombre'),
            'email' => $this->ask('Correo'),
            'password' => $this->secret('Contraseña (mínimo 10 caracteres)'),
        ];

        $validator = Validator::make($datos, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:administradores_plataforma,email'],
            'password' => ['required', 'string', 'min:10'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        AdministradorPlataforma::create($validator->validated());
        $this->info('Superadministrador creado. Entra por '.route('plataforma.login'));

        return self::SUCCESS;
    }
}
