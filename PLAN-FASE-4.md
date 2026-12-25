# Fase 4: compras, recetas, kardex y reportes

**Se acepta cuando** el stock teórico es igual al cálculo hecho a mano.

Plan aprobado el 25/12/2026 con las opciones recomendadas.

## Módulos
- **21. Insumos y proveedores.** Hecho. Unidad, stock mínimo, ingresos, mermas, conteo y kardex por local.
- **22. Compras.** Proveedor, comprobante, cantidades, costo y conversión (saco a kg, caja a unidad). Una compra errada se anula, no se edita.
- **23. Recetas.** Opcionales, con preparaciones (subrecetas), por presentación. Reservan al enviar y consumen al preparar.
- **24. Costos y kardex.** Costo promedio por local, guardado en cada venta. Kardex con filtros y Excel. Consumo sin receta: inicial + compras - conteo final.
- **25. Reportes.** Ventas, anulaciones, descuentos, diferencias de caja, stock, mermas y sobrantes. Con Excel.
- **26. Aceptación.** Una semana simulada, comparada con un cálculo independiente y a mano.

## Decisiones
- Si falta un insumo de la receta se avisa y se deja vender. Cada local puede elegir bloquear.
- Se guarda el costo con IGV y sin IGV; se calcula sin IGV. Falta que el contador lo confirme.
- Una compra en efectivo sale de la caja solo si se marca: queda como gasto del turno abierto.
- El almacenero ve los costos de compra, no el margen de los platos.
- El pollo crudo es insumo; al hornear se descuenta y suma pollos listos.
- Los extras y opciones no descuentan insumos en esta fase.
- Las ventas anteriores a esta fase saldrán "sin costo", no con costo cero.

## Cómo quedó el módulo 21
- Las cantidades se guardan en gramos, mililitros o unidades enteras. En pantalla se escriben en kilos o litros, con punto o coma y hasta 3 decimales.
- El insumo vale para toda la empresa; el saldo y el mínimo son de cada local.
- El saldo solo cambia con un movimiento, y la base de datos no deja editar ni borrar movimientos. Un error se corrige con un conteo.
- La unidad no se cambia si ya hay movimientos. Un insumo con stock no se desactiva.
- Un proveedor puede no tener RUC; si lo tiene, se valida y no se repite.

## Prueba manual del módulo 21
1. Como almacenero o dueño, abre **Insumos** y crea "Papa" en kilos, con mínimo 20.
2. Registra un ingreso de 60.5 con motivo "Stock inicial". El saldo debe ser 60.5 kg.
3. Registra una merma de 100: debe rechazarla. Registra una de 0.5: quedan 60 kg.
4. Cuenta 19.8: el kardex muestra el ajuste de -40.2 kg y sale "Por comprar".
5. Intenta desactivarla: debe pedir dejarla en cero.
6. En **Proveedores**, crea uno con RUC 20131312955 y otro sin RUC. Un RUC mal escrito debe rechazarse.
7. Entra como mozo: no debe ver Insumos ni Proveedores.
