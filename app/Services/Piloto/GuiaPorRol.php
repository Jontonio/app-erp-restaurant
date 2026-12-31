<?php

namespace App\Services\Piloto;

use App\Enums\Rol;

/**
 * Qué hace cada rol en el día y qué hace si algo falla. Usa las mismas palabras que las
 * pantallas: si cambia un botón, cambia aquí.
 */
class GuiaPorRol
{
    /**
     * @return array<string, list<string>> Pasos por título
     */
    public function de(Rol $rol): array
    {
        return match ($rol) {
            Rol::Mozo => $this->mozo(),
            Rol::Cajero => $this->cajero(),
            Rol::Cocina => $this->cocina(),
            Rol::Almacenero => $this->almacenero(),
            Rol::Administrador => $this->administrador(),
            Rol::Contador => ['Lo que revisas' => [
                'En “Comprobantes” descargas el Excel del mes. En “SUNAT” ves la respuesta de cada boleta y factura.',
                'En “Facturación” se cambian el RUC, el régimen de IGV, la clave SOL, el certificado y las series.',
            ], 'Si se corta la red' => [
                'Las boletas y facturas se envían solas cuando vuelve. En “SUNAT” ves cuáles faltan y hasta cuándo hay plazo.',
            ], 'Al terminar' => [
                'Toca “Salir”, sobre todo si la computadora no es tuya.',
            ]],
            Rol::Dueno => ['Solo el dueño' => [
                'En “Facturación” se cambian el régimen de IGV, la clave SOL, el certificado y las series. No los cambies a mitad del servicio.',
            ], ...$this->administrador()],
        };
    }

    /**
     * @return array<string, list<string>>
     */
    private function mozo(): array
    {
        return [
            'Al empezar' => [
                'Toca tu nombre y escribe tu PIN. No atiendas con el nombre de otra persona.',
                'Con conexión, abre “Mesas” y “Pedidos” una vez: así la tableta los guarda por si se corta la red.',
            ],
            'Durante el servicio' => [
                'Toca una mesa verde y “Abrir mesa”. Luego “Agregar platos”, elige y toca “Enviar pedido”.',
                'El pedido ya está en el sistema cuando aparece en “Ya enviado”.',
                'Cuando salga el aviso “Listo”, recoge el plato y toca “Recogido”.',
                'Si el cliente pide la cuenta, toca “Pedir la cuenta”. Si después quiere algo más, “Seguir pidiendo”.',
                'Para quitar un plato enviado, toca “Anular”: un administrador lo autoriza con su PIN.',
            ],
            'Si se corta la red' => [
                'Sigue tomando pedidos en las cuentas que ya abriste. No se puede abrir una mesa nueva hasta que vuelva.',
                'Los pedidos quedan guardados en esa tableta y la cocina todavía no los ve: avísale en persona, en un papel con la mesa y los platos.',
                'No vuelvas a escribir el pedido: se enviará solo una vez, cuando vuelva la red.',
                'No borres los datos del navegador ni prestes la tableta mientras diga “sin enviar”.',
                'Si dice “Vuelve a entrar para enviarlos”, entra otra vez con tu PIN en esa misma tableta.',
                'Si sale “No se envió”, lee el motivo y toca “Corregir”. “Descartar” lo borra para siempre.',
            ],
            'Al terminar' => [
                'Revisa que tu tableta no tenga pedidos sin enviar y recién entonces toca “Salir”.',
            ],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function cajero(): array
    {
        return [
            'Al empezar' => [
                'Cuenta el efectivo de la caja, escríbelo en “Efectivo inicial” y toca “Abrir turno”.',
                'En “Impresión” debe decir “El programa de la PC está conectado”.',
            ],
            'Durante el servicio' => [
                'Toca la cuenta, revisa lo que falta, elige el medio de pago y toca “Cobrar”.',
                'Si el cliente pide boleta o factura, elígela antes de cobrar. Si ya cobraste, usa “Dar boleta o factura” en “Ventas del turno”.',
                'Anota cada salida de dinero en “Gasto o retiro” en el momento.',
                'Una venta mal cobrada se corrige con “Anular” o con “Devolver o corregir”, con el PIN de un administrador.',
            ],
            'Si se corta la red o no responde el sistema' => [
                'Sin conexión no se puede cobrar en el sistema. Anota en papel la mesa, el monto, el medio de pago y la hora, y guarda el dinero aparte.',
                'Cuando vuelva, regístralo antes de atender cuentas nuevas y emite entonces la boleta o factura.',
                'Si se cortó justo al tocar “Cobrar”, no cobres de nuevo: busca primero la venta en “Ventas del turno”.',
            ],
            'Si no sale el ticket' => [
                'Mira “Impresión”. Si pregunta si salió el papel, revisa la ticketera antes de responder.',
                'La venta ya está registrada aunque no salga el papel: no la cobres otra vez.',
            ],
            'Al terminar' => [
                'Registra todo lo que anotaste en papel.',
                'Toca “Cerrar turno”, cuenta billetes y monedas y escribe lo que hay de verdad, aunque no cuadre.',
            ],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function cocina(): array
    {
        return [
            'Al empezar' => [
                'Elige tu estación y toca “Activar sonido” si aparece.',
                'En “Agotados”, marca lo que hoy no hay.',
            ],
            'Durante el servicio' => [
                'Toca “Preparar” al empezar un plato y “Listo” al terminarlo: así se descuenta el stock y se avisa al mozo.',
                'No prepares lo que diga “ANULADO”.',
                'Si te equivocas, usa “Deshacer” en “Listos hace poco”.',
            ],
            'Si se corta la red' => [
                'La pantalla deja de recibir comandas: trabaja con los papeles que traigan los mozos y guárdalos.',
                'Al volver la red llegan juntas las comandas atrasadas. Compáralas con los papeles antes de cocinar.',
                'Las que ya salieron, márcalas “Todo listo”. No las prepares otra vez.',
            ],
            'Al terminar' => [
                'No dejes comandas en la pantalla: marca “Listo” lo que ya salió.',
            ],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function almacenero(): array
    {
        return [
            'Al empezar' => [
                'Registra en “Stock” la producción del día y lo que ingresó.',
                'Registra las facturas de proveedores en “Compras”.',
            ],
            'Durante el día' => [
                'Anota las mermas y la comida del personal en el momento, con su motivo.',
                'El saldo no se corrige a mano: si no coincide, haz un “Conteo físico”.',
            ],
            'Si se corta la red' => [
                'Anota en papel qué entró y qué se botó, con la hora, y regístralo cuando vuelva.',
            ],
            'Al terminar' => [
                'Cuenta los pollos y las porciones que quedaron y regístralo antes de que el administrador cierre el día.',
            ],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function administrador(): array
    {
        return [
            'Antes del primer día' => [
                'Revisa la carta con sus precios, los salones y mesas, las estaciones y las cajas.',
                'Crea a cada persona en “Usuarios”, con su propio PIN, y crea tu PIN de autorización en “Mi cuenta”.',
                'Vincula cada tableta y computadora en “Equipos”, desde ese mismo equipo.',
                'Imprime una prueba en cada ticketera desde “Impresoras”.',
                'Registra el stock inicial con un conteo.',
                'Haz un ensayo con tu equipo: toma pedidos, apaga el wifi unos minutos, vuelve a encenderlo y comprueba que llegaron una sola vez.',
                'Imprime esta guía para cada puesto y ten papel y lapicero para un corte.',
            ],
            'Cada mañana del piloto' => [
                'Abre “Piloto” y mira el día anterior. Lo rojo se resuelve antes de abrir.',
                'Pregunta a mozos, cocina y caja si se perdió algo y confirma el día.',
                'En “SUNAT”, revisa que no haya rechazados.',
            ],
            'Si se corta la red o no responde el sistema' => [
                'Avisa a todos: la cocina trabaja con papeles y la caja anota los cobros.',
                'Prueba con otra conexión, por ejemplo los datos de un celular. Si funciona, el problema es la red del local; si no, llama a soporte.',
                'Al volver, comprueba que ninguna tableta tenga pedidos sin enviar y que la caja registró sus papeles.',
                'Anota la hora del corte y cuánto duró: sirve para confirmar el día en “Piloto”.',
            ],
            'Al terminar' => [
                'Comprueba que no queden pedidos sin enviar en las tabletas ni tickets en “Impresión”.',
                'Con los turnos cerrados y las cuentas cobradas, decide los sobrantes en “Cierre del día”.',
            ],
            'Para terminar el piloto' => [
                'Hacen falta '.AvancePiloto::META.' días seguidos sin pérdidas. Si un día se pierde algo, la cuenta vuelve a empezar.',
                'Si algo se perdió, dilo: el piloto sirve para encontrarlo.',
            ],
        ];
    }
}
