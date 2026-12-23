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
