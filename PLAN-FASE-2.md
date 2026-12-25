# Fase 2: caja, stock simple y nota de venta

**Se acepta cuando** la caja cuadra al céntimo y el stock coincide con el conteo. No incluye boleta, factura ni SUNAT (fase 3), ni compras, recetas o costos (fase 4).

## Módulos, en este orden
8. **Stock base.** Cada producto elige `porcion_dia`, `fraccion` (octavos), `unidad` o `sin_control`. Todo cambio es un movimiento con usuario, fecha y motivo; nunca se edita el saldo. *Se acepta si el saldo siempre es la suma de sus movimientos.*
9. **Stock en pedidos.** Enviar reserva, preparar consume, anular libera o registra merma; los combos descuentan cada parte. En 0 se agota solo en todas las tabletas. *Se acepta si dos mozos no venden el último plato.*
10. **Turnos de caja.** Apertura con monto inicial, gastos menores, retiros, arqueo y diferencia. *Se acepta si el efectivo esperado cuadra al céntimo.*
11. **Cobro y nota de venta.** Efectivo con vuelto, tarjeta, Yape, Plin y pago mixto; dividir por persona, plato o monto; descuentos con límite por rol. *Se acepta si dos cobros a la vez no cobran dos veces y las partes suman el total exacto.*
12. **Impresión de 80 mm.** Cola en el servidor y un programa pequeño en la PC del local, para comandas de respaldo, precuenta y nota de venta. *Se acepta si apagar la ticketera no pierde ni repite tickets.*
13. **Cierre del día.** Conteo, sobrantes (merma, comida del personal o saldo para mañana), notas de venta sin convertir y resumen por medio de pago. *Se acepta si un día simulado completo cuadra en caja y stock.*

## Tablas nuevas (todas con empresa y local)
- Stock: `existencias` (saldo y reservado), `movimientos_stock` (solo inserción), `conteos`. Las presentaciones guardan cuántos octavos gastan.
- Caja: `cajas`, `turnos_caja`, `movimientos_caja`.
- Venta: `ventas`, `venta_items`, `pagos`, `series`. La venta queda separada del pedido y no se modifica.
- Impresión: `impresoras`, `trabajos_impresion`.

## Reglas de trabajo
- Bloqueos siempre en el orden mesas, pedido, platos, stock y caja, para evitar cruces. Importes en decimal.
- Al terminar el módulo 11, el cobro reemplaza al cierre provisional de la fase 1.
- Cada módulo: respaldo previo, pruebas en `erp_pruebas`, prueba en Chrome y guía manual. Actualizo `erp_central` solo con tu permiso.

## Dudas (con "ok a todo" uso lo recomendado)
1. ¿El cajero toma pedidos para llevar y delivery? *Recomiendo que sí, solo esos.*
2. ¿Quién registra la producción del día y los conteos? *Administrador y almacenero.*
3. Las compras llegan en la fase 4: ¿cómo entran las gaseosas? *Con un ingreso manual con motivo, sin costo.*
4. Al anular una bebida ya enviada, ¿vuelve al stock? *Quien autoriza elige: vuelve o es merma.*
5. ¿Qué descuento da el cajero sin permiso? *Hasta 10 %, configurable; por encima, PIN de un administrador.*
6. ¿Se redondea el total en efectivo? *No por ahora; confírmalo con tu contador.*
7. ¿Se puede cobrar sin conexión? *No: solo tomar pedidos, para que la caja siempre cuadre.*
8. ¿Qué ticketera tienes (modelo; USB o red) y la PC de caja usa Windows? *Lo necesito antes del módulo 12; no frena los anteriores.*

## Estado al 24/12/2026
Hechos y con pruebas (363 en verde): módulos 8 a 13. El día simulado completo cuadra en caja y stock, también en el navegador. Las dudas 1 a 7 se resolvieron con lo recomendado.

## Pendientes
1. **Probar con la ticketera real (duda 8).** El programa se probó con una ticketera de red simulada. Falta comprobar en el local la impresión por USB, el corte, las tildes y el instalador.
2. **Otras bases.** `erp_central` quedó al día el 24/12/2026, con las tablas de impresión. Al actualizar otra base, correr las migraciones y `RolSeeder`: sin las tablas de impresión fallan los pedidos y los cobros.

## Resuelto después
- **Anular una nota de venta.** Desde "Ventas del turno", con motivo y PIN de un administrador, solo mientras el turno siga abierto. El dinero sale del turno, el número no se reutiliza y la cuenta vuelve a quedar por cobrar. No mueve stock.
- **Turno abandonado.** Un administrador lo cuenta y lo cierra desde Caja o desde Cierre del día; la observación es obligatoria.
- **Unir mesas con cobros parciales.** Se rechaza si la mesa que se absorbe ya tiene cobros: antes se perdía lo cobrado.
- **Cierre provisional.** Se quitó. Una cuenta termina cobrada, o vacía después de anular sus platos con motivo. Si el cliente se va sin pagar, se anulan los platos o se cobra con un descuento total autorizado. Las cuentas antiguas conservan su estado.
- **Cajero con pedidos sin mesa.** Toma pedidos para llevar y delivery, asigna repartidor y anula platos con el PIN de un administrador. No atiende mesas.
- **Prueba en el navegador.** Se siguió la guía manual en Chrome con una base desechable, sin errores.
- **Impresión.** El servidor guarda cada ticket en una cola, dentro de la misma operación que registra el pedido o el cobro. Un programa en la PC del local (`resources/impresion/impresion-erp.ps1`) los imprime por red o por USB. Salen solos la comanda, el aviso de plato anulado, la precuenta y la nota de venta, según lo que se marque en **Impresoras**. Si la ticketera está apagada, esperan; si se corta a la mitad, quedan en "Revisar" y decide una persona.

## Guía manual
1. `php artisan serve` y entrar con `dueno@demo.test` / `password`. En **Stock**, el pollo debe mostrar 10 pollos (lo crea `CajaDemoSeeder`).
2. En la tableta del mozo (PIN 1234), abrir una mesa y pedir 1/2 pollo y 2 gaseosas. En Stock, "En cocina" debe mostrar 4/8 y 2.
3. En **Caja**, abrir el turno con 100, tocar la mesa y cobrar "Entre personas" con 2: la primera parte en efectivo con 50 (revisar el vuelto y "Imprimir ticket") y el resto con Yape. La mesa queda libre.
4. Un descuento mayor al 10 % debe pedir el PIN 9999 del dueño.
5. Registrar un gasto y cerrar el turno contando billetes: debe decir "La caja cuadra".
6. Cobrar una mesa y anular esa venta con el PIN 9999: la mesa vuelve a estar por cobrar y el ticket dice ANULADA.
7. Con el turno de un cajero abierto, entrar como dueño a **Cierre del día** y usar "Contar y cerrar".
8. En **Cierre del día**, decidir el sobrante del pollo y cerrar.
9. Como cajero, crear un pedido **Para llevar**, anular sus platos con el PIN 9999 y usar "Cerrar pedido sin consumo".
10. En **Impresoras**, seguir los pasos para instalar el programa en la PC, agregar la ticketera e "Imprimir prueba". Revisar tildes, ancho y corte.
11. Apagar la ticketera, cobrar una mesa y encenderla: la nota debe salir una sola vez. En **Impresión** se ve la cola.
