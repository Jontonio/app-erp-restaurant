# Fase 4: compras, recetas, kardex y reportes

**Se acepta cuando** el stock teórico es igual al cálculo hecho a mano.

Plan aprobado el 25/12/2026 con las opciones recomendadas.

## Módulos
- **21. Insumos y proveedores.** Hecho. Unidad, stock mínimo, ingresos, mermas, conteo y kardex por local.
- **22. Compras.** Hecho. Proveedor, comprobante, conversión (saco a kg, caja a unidad), costo, IGV, pago con la caja y anulación.
- **23. Recetas.** Hecho. Opcionales, con preparaciones (subrecetas), por presentación. Reservan al enviar y consumen al preparar.
- **24. Costos y kardex.** Hecho. Costo promedio por local, guardado en cada venta. Kardex con filtros y Excel. Consumo sin receta: inicial + compras - conteo final.
- **25. Reportes.** Hecho. Ventas, anulaciones, descuentos, diferencias de caja, stock, mermas y sobrantes. Con Excel.
- **26. Aceptación.** Hecho. Una semana simulada, comparada con un cálculo independiente y a mano.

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

## Cómo quedó el módulo 22
- Cada línea lleva cantidad y contenido: 3 sacos de 50 kg suben 150 kg. El contenido de la última compra se propone solo.
- El IGV se copia del comprobante; el sistema no aplica ninguna tasa. Se reparte por importe entre las líneas marcadas, y la última recibe los céntimos que falten.
- Si el IGV no figura aparte, se deja vacío y todo el importe cuenta como costo.
- Un mismo comprobante del proveedor no se registra dos veces, salvo que se anule.
- Anular quita lo que la compra sumó, aunque parte ya se haya usado: el saldo puede quedar negativo hasta registrar la correcta.
- Pagar con la caja sigue las reglas del cobro: el turno propio, o cualquiera del local si es administrador. El almacenero registra compras, pero no saca efectivo.
- Al anular una compra pagada con la caja, el efectivo vuelve si ese turno sigue abierto. Si ya cerró, su arqueo no cambia.

## Prueba manual del módulo 22
1. En **Compras**, pulsa "Nueva compra": factura F001-123, 3 de Papa, cada uno trae 50, importe 540. Debe decir "Sube el stock en 150 kg".
2. Regístrala y mira el kardex de Papa en **Insumos**: +150 kg con el número de factura.
3. Repite la misma factura: debe rechazarla.
4. Registra otra con IGV y dos líneas, una sin marcar "Lleva IGV": el IGV va solo a la marcada.
5. Con un turno abierto, paga una con la caja: en **Caja** aparece como gasto y baja el efectivo esperado.
6. Anúlala: el stock baja y el efectivo vuelve al turno.
7. Entra como almacenero: puede comprar, pero no le sale la opción de pagar con la caja.

## Cómo quedó el módulo 23
- La receta es por presentación (Lomo personal y Lomo fuente pueden gastar distinto). Un combo no lleva receta: cada plato del combo usa la suya.
- Una preparación (salsa, aderezo) tiene su receta y lo que rinde una tanda. No tiene stock propio: al vender se abre en sus insumos. Puede llevar otras preparaciones, hasta 4 niveles, y no puede contenerse a sí misma.
- Al enviar, cada plato guarda una foto de lo que gasta por unidad. Cambiar la receta después no cambia lo que ya está en cocina.
- Al enviar se reserva; cuando la cocina empieza el plato se descuenta. Anular antes de empezar libera la reserva. Anular un plato ya hecho registra la anulación y la merma: el insumo no vuelve.
- Si falta insumo se vende igual, el saldo queda negativo y en **Insumos** sale "Falta … para lo que está en cocina". En **Recetas** cada local puede elegir bloquear: entonces el plato no se envía.
- La producción del día (pollos a la brasa, porciones) puede tener receta: hornear 3 pollos descuenta 3 pollos crudos. Lo que rinde se escribe en pollos o porciones.
- No se cambia la unidad de un insumo o una preparación que ya está en una receta.
- Los extras y opciones no descuentan insumos (decisión de la fase).

## Prueba manual del módulo 23
1. En **Insumos**, crea Carne (kg), Papa (kg) y Aceite (L), y dales un ingreso inicial.
2. En **Recetas**, crea la preparación "Aderezo" en kilos; pon que una tanda rinde 2 y lleva 0.2 de Aceite.
3. Toca "Lomo saltado · Personal": 0.2 de Carne, 0.25 de Papa y 0.05 de Aderezo. Guarda y vuelve a abrirla: debe decir "Carne: 0.2 kg … Aceite: 0.005 L".
4. Como mozo, envía 3 lomos. En **Insumos**, la carne dice "0.6 kg en cocina" y el saldo no cambia.
5. En **Cocina**, empieza los lomos: la carne baja 0.6 kg; el kardex dice "Venta".
6. Anula uno ya hecho: el kardex muestra la anulación y la merma de 0.2 kg.
7. En **Recetas**, pulsa "Bloquear" y envía más lomos de los que alcanzan: debe rechazarlo con "No alcanza Carne…".

## Cómo quedó el módulo 24
- Costo promedio ponderado por local, por gramo, mililitro, unidad u octavo. Se guarda sin IGV y con IGV; los cálculos usan el sin IGV.
- Solo lo cambian las compras y la producción. Anular una compra no lo cambia. Si el saldo estaba en cero o negativo, el precio nuevo reemplaza al anterior.
- Un pollo horneado hereda el costo del pollo crudo que gastó.
- Cada movimiento guarda su costo, y cada línea de venta guarda el costo al cobrarla (insumos de la receta + stock del producto + partes del combo). Cobrar por monto lleva la parte proporcional.
- Una línea sin receta ni stock, o con un insumo que nunca se compró, queda "sin costo" (nulo), no cero. Las ventas de antes de esta fase también.
- **Kardex** (almacenero, administrador, dueño): filtra por insumo o producto, tipo de movimiento y fechas; muestra costo por kilo/litro/unidad y el valor. El Excel trae el kardex completo y el consumo.
- Consumo del período: inicial + lo que entró − el último conteo del período. Se compara con lo que dicen las recetas y las mermas; la diferencia se valora al costo promedio actual. Sin conteo en el período no hay consumo real.

## Prueba manual del módulo 24
1. Compra 10 kg de Carne a S/ 250 y luego 10 kg a S/ 300. En **Kardex** las compras salen a S/ 25.00 y S/ 30.00.
2. Vende 2 lomos y cóbralos. En la base, `venta_items.costo` es 0.2 × 2 kg × S/ 27.50 más el resto de la receta.
3. Un plato sin receta sale "sin costo" en **Reportes**.
4. Cuenta la carne en **Insumos**. En **Kardex**, el consumo muestra el consumo real y la diferencia con su valor.
5. Descarga el Excel: dos hojas, Kardex y Consumo.

## Cómo quedó el módulo 25
- **Reportes** (dueño y administrador; nuevo permiso "reportes.ver"). El almacenero no lo ve.
- Por local y período: vendido, descuentos, anulado, costo y margen (sobre lo que tiene costo), por plato, por medio de pago, anulaciones (ventas y platos, con motivo y quién autorizó), descuentos, diferencias de caja por turno, mermas y sobrantes de conteo valorizados, y stock de insumos valorizado.
- El Excel trae una hoja por tabla, con números de verdad (se pueden sumar y filtrar).

## Prueba manual del módulo 25
1. Haz una venta con descuento, anula otra venta y anula un plato.
2. Registra una merma y un conteo con sobrante. Cierra el turno con una diferencia.
3. En **Reportes** debe salir todo eso en su tabla. Descarga el Excel y revisa las hojas.
4. Entra como almacenero: no ve Reportes.

## Cómo quedó el módulo 26
- `tests/Feature/Stock/AceptacionFase4Test.php` simula una semana: compras a dos precios, subrecetas, mermas, anulaciones antes y después de preparar, cobros, y un conteo final.
- Las cifras esperadas (saldos, costo promedio, costo de cada venta y consumo real) se calcularon a mano; el cálculo está en los comentarios. Coinciden.

## Pendiente de la fase 4
- Que el contador confirme el uso del costo sin IGV.
- Recetas para extras y opciones (decisión: fuera de esta fase).
- Hecho el 27/12/2026: `RecetasDemoSeeder` carga insumos, una compra y recetas de ejemplo en la pollería demo. En una base existente: `php artisan db:seed`.
- El margen del reporte no descuenta el IGV del precio de venta: es precio con IGV contra costo sin IGV. Revisarlo con el contador.
- Probar en el navegador con datos reales el flujo completo enviar → cocina → descuento de insumos (las pruebas automáticas lo cubren; en el navegador solo se probó lo de abajo).

## Prueba en el navegador (25/12/2026, base de desarrollo)
- Como Dueño Demo: el menú muestra Kardex, Reportes y Recetas.
- En **Recetas** se creó la preparación "Salsa criolla", se le puso 0,5 kg de Cebolla (escrito con coma) y quedó "Rinde 1 kg".
- En **Insumos** se creó "Cebolla".
- **Kardex** y **Reportes** cargan con sus filtros y tablas vacías; "Descargar Excel" de Reportes bajó el archivo.
- Para que el menú muestre Reportes en una base existente hay que volver a correr `php artisan db:seed --class=RolSeeder` (permiso nuevo "reportes.ver").
