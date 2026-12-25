# Fase 4: compras, recetas, kardex y reportes

**Se acepta cuando** el stock teórico es igual al cálculo hecho a mano.

Plan aprobado el 25/12/2026 con las opciones recomendadas.

## Módulos
- **21. Insumos y proveedores.** Hecho. Unidad, stock mínimo, ingresos, mermas, conteo y kardex por local.
- **22. Compras.** Hecho. Proveedor, comprobante, conversión (saco a kg, caja a unidad), costo, IGV, pago con la caja y anulación.
- **23. Recetas.** Hecho. Opcionales: por presentación al vender, por pollo o porción al producir, y de preparaciones (subrecetas).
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
- Hay tres recetas: **al vender** una presentación, **al producir** un pollo o una porción, y la de una **preparación** (aderezo, salsa).
- Un pollo a la brasa usa dos: el pollo crudo y el aderezo se gastan al hornear; las papas, al vender cada 1/4.
- Las preparaciones llevan su propio stock. Se registran en Insumos con "Preparé": bajan sus insumos y sube lo preparado.
- Al enviar el pedido se reservan los insumos y al empezar el plato se gastan. Anular antes los libera; después, es merma.
- Cada plato guarda lo que gasta al enviarse: cambiar la receta no altera pedidos anteriores.
- Si falta un insumo se vende igual y queda en negativo. Cada local puede elegir "No vender sin insumos".
- Un producto sin control pasa solo a "Por receta" al escribirla, y vuelve al quitarla.
- Al preparar se redondea al gramo o mililitro por tanda. Un insumo contado en unidades no admite fracciones: medio pollo crudo se rechaza.
- Un error de producción se corrige con conteos: contar menos pollos no devuelve los insumos gastados.

## Prueba manual del módulo 23
1. En **Insumos** crea Pollo crudo (unidades, 10), Ají (2 kg) y Papa (20 kg) con sus ingresos, y Aderezo (litros) sin stock.
2. En **Recetas**, como nueva preparación, elige Aderezo: 1 kg de Ají, salen 4 L.
3. En Pollo a la brasa, "Al producir": 1 Pollo crudo y 0.25 L de Aderezo. En "Al vender 1/4": 0.3 kg de Papa.
4. En **Insumos**, registra 2 L de Aderezo preparado: el Ají baja a 1.5 kg.
5. En **Stock**, produce 6 pollos: quedan 4 crudos y 0.5 L de Aderezo.
6. Pide 5 de 1/4: Papa muestra "1.5 kg en pedidos". Al empezarlos en cocina, baja a 18.5 kg.
7. Pulsa "No vender sin insumos", cuenta Papa en 0.1: el 1/4 debe salir agotado.
