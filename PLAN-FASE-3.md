# Fase 3: boleta, factura, nota de crédito y SUNAT

**Se acepta cuando** SUNAT beta acepta un caso de cada documento. Emitir con validez real queda para el piloto (fase 5).

## Módulos
- **14. Datos fiscales.** Hecho. Régimen y tasas, domicilio, certificado y clave SOL cifrados, series por caja.
- **15. Emisión.** Hecho. Base e impuesto al céntimo y XML firmado.
- **16. Caja.** Hecho. Boleta, factura o nota de venta al cobrar; conversión sin volver a cobrar; ticket con QR, PDF y enlace.
- **17. Envío.** Hecho. Cola con reintentos, resumen diario de boletas y aviso antes de cada vencimiento.
- **18. Correcciones.** Hecho. Nota de crédito y baja, con autorización y devolución en caja.
- **19. Control.** Hecho. Aceptados, rechazados y pendientes, Excel para el contador y notas de venta sin convertir.
- **20. Aceptación.** Hecho el 25/12/2026. Un caso de cada documento contra SUNAT beta.

## Cómo quedó el módulo 16
- Toda venta conserva su número interno (NV). La boleta o factura se emite en la misma operación: si no se puede emitir, no se cobra nada.
- Se propone boleta solo si la facturación está completa; si falta algo, nota de venta. Un descuento total queda como nota de venta.
- Una venta con boleta o factura no se anula: se corregirá con nota de crédito (módulo 18).
- Mientras `FACTURACION_PRODUCCION` sea `false`, todo comprobante sale marcado como prueba, y la marca queda guardada.
- El QR sigue el anexo VI de la RS 114-2019/SUNAT. El enlace para el cliente va firmado y vence al año.

## Cómo quedó el módulo 17
- Boleta y factura salen solas al cobrar, cada una con su propia constancia. Cobrar no espera a SUNAT.
- El resumen diario queda como segunda vía: solo lleva las boletas que no pudieron ir solas. La norma permite elegir, y la constancia individual dice qué pasó con cada boleta.
- Si no hubo respuesta, se pregunta a SUNAT antes de volver a mandar. Siempre va el mismo archivo, con el mismo número.
- Un comprobante de prueba solo va a SUNAT beta. Uno real solo sale de un servidor con `FACTURACION_PRODUCCION=true`.
- Un rechazo no se reintenta: se emite otro comprobante desde "Emitir otro" (módulo 18).
- Greenter no pone la tasa en el resumen y SUNAT beta lo rechaza (error 2992): la agregamos antes de firmar.

| Documento | Último día para enviarlo, contado desde el siguiente al de emisión | Norma |
| --- | --- | --- |
| Factura | 3.er día calendario | RS 097-2012 art. 12.1, texto de la RS 000048-2026 |
| Boleta sola | 5.º día calendario | RS 097-2012 art. 12, texto de la RS 114-2019 |
| Boleta en resumen | 7.º día calendario | RS 097-2012 art. 21, texto de la RS 114-2019 |

## Cómo quedó el módulo 18
- Si el cliente ya recibió el comprobante, sale una nota de crédito. Si no se le entregó, se da de baja. Si SUNAT lo rechazó o venció, no hay nada que anular: se emite otro o se devuelve el dinero.
- Devolver puede ser todo o algunos platos. El dinero sale del turno abierto de quien devuelve, aunque la venta sea de otro turno. No cambia el stock ni reabre la cuenta.
- Cambiar el cliente anula el comprobante y emite otro por la misma venta, sin mover dinero.
- Siempre autoriza un administrador. Un comprobante se anula una sola vez.
- La nota usa la tasa del comprobante que corrige, aunque después haya cambiado.
- La nota y la baja esperan a que SUNAT acepte el comprobante.

| Corrección | Último día | Norma |
| --- | --- | --- |
| Baja | 7.º día calendario, contado desde el siguiente al de emisión | RS 097-2012 art. 14, texto de la RS 000048-2026 |
| Nota por cliente equivocado | 10.º día hábil del mes siguiente. No se descuentan feriados, así que puede cerrar antes | RS 097-2012 art. 22.3 |
| Nota por devolución | Sin plazo en la norma | RS 097-2012 art. 22 |

## Cómo quedó el módulo 19
- **Comprobantes** (dueño o administrador) muestra un mes de un local o de todos los suyos, con lo que respondió SUNAT.
- Suman los aceptados, los que faltan enviar y los que están por revisar. Las notas de crédito restan, en el mes en que se emiten. No suman los rechazados, los fuera de plazo ni las bajas que SUNAT aceptó.
- El Excel trae cuatro hojas: Resumen, Comprobantes, No suman y Notas de venta. Hasta 20 000 documentos por archivo.
- Un servidor en producción no cuenta los documentos de prueba.
- Una nota de venta se puede convertir aunque su turno ya se haya cerrado. El comprobante sale con la fecha del día en que se convierte.
- El cierre del día lista las notas de venta sin convertir y las guarda en su resumen. No impiden cerrar.

## Cómo quedó el módulo 20
SUNAT beta aceptó todo, sin observaciones, por el mismo camino que usa la caja:

| Documento | Casos |
| --- | --- |
| Boleta y factura | 10.5 % (restaurante MYPE) y 18 % (general), con descuento |
| Nota de crédito de boleta y de factura | Por algunos platos y por el total |
| Cambio de RUC | Nota de crédito y factura nueva |
| Comunicación de baja | Factura |
| Resumen diario | Alta y anulación de boletas |

La prueba se repite cuando haga falta. Sale a internet, así que no corre con las demás. Deja los XML y las constancias en `storage/app/private/aceptacion-sunat`.

**El servidor necesita dos procesos encendidos:** `php artisan queue:work` y `php artisan schedule:run` cada minuto (o `schedule:work`). En desarrollo, `composer run dev` levanta los dos.

## Por comprobar
- El contador revisa el Excel y dice si le falta alguna columna.
- El contador confirma qué hacer con las notas de venta de días anteriores: al convertirlas, la boleta lleva la fecha de hoy.
- El contador confirma los motivos que usamos: 01 al anular todo, 02 por RUC equivocado y 07 al devolver algunos platos.
- El contador confirma el plazo para cambiar el cliente. Las fuentes de SUNAT no coinciden (10.º o 15.º día hábil) y usamos el más corto.
- Si SUNAT rechaza una nota de crédito, el sistema avisa pero no emite otra: hay que verlo con el contador.
- El contador confirma el régimen y que todo lo que se vende va gravado.
- Si algún cliente es principal contribuyente con ingresos de 300 UIT o más: la RS 044-2019 lo obliga a usar OSE o SEE-SOL, y este envío directo no le sirve. Falta confirmar si ese monto sigue vigente.
- La consulta de comprobantes sin respuesta solo existe en producción: se comprueba en el piloto.

## Guía manual del módulo 20
1. Con internet, en PowerShell: `$env:SUNAT_BETA=1; php artisan test --compact tests/Feature/Facturacion/AceptacionSunatTest.php; Remove-Item Env:SUNAT_BETA`. Usa la base `erp_pruebas`, no la real.
2. Deben pasar los 10 casos. Si alguno falla por falta de respuesta, repetir: SUNAT beta a veces no contesta.
3. Abrir `storage/app/private/aceptacion-sunat`: cada `R-….zip` es la constancia de SUNAT.

## Guía manual del módulo 19
1. Cobrar una boleta, una factura y una nota de venta. Devolver la boleta con nota de crédito.
2. Entrar a **Comprobantes**: la nota de crédito resta y la nota de venta aparece abajo.
3. "Descargar Excel" y comparar el total del Resumen con la suma de la hoja Comprobantes.
4. "Dar boleta o factura" en la nota de venta: desaparece de la lista y la boleta entra en la suma.
5. En **Cierre del día**, con otra nota de venta cobrada, revisar que aparezca por su número.

## Guía manual del módulo 18
1. Correr las migraciones y levantar `composer run dev`. Abrir turno en **Caja**.
2. Cobrar una boleta con dos platos. En Ventas del turno, "Devolver o corregir" → Devolver dinero → Algunos platos → Sí, ya la recibió. Sale una nota de crédito y "Mi turno" resta lo devuelto.
3. Cobrar una factura y esperar "Aceptado" en **SUNAT**. Cambiar el cliente a otro RUC: sale la nota y una factura nueva, y el efectivo no cambia.
4. Cobrar otra factura y devolver todo con "No se le entregó": aparece en **SUNAT**, sección Bajas, y pasa a "Aceptado" en unos minutos.
5. Entrar como cajero: pide el PIN de un administrador.
6. Cerrar el turno y abrir otro: "Corregir un comprobante de otro turno" encuentra la boleta por su número.

## Guía manual del módulo 17
1. Correr las migraciones y levantar `composer run dev`.
2. Cobrar con boleta y con factura. En **SUNAT** (dueño o administrador) pasan a "Aceptado" en segundos; "Constancia" descarga el ZIP.
3. Desconectar internet y cobrar otra: se cobra igual y queda "Por enviar". Al reconectar sale sola en unos minutos, con el mismo número.
4. Apagar la cola más de 15 minutos con algo pendiente: Caja avisa que el envío está detenido.

## Guía manual del módulo 16
1. Correr las migraciones. Como dueño, completar **Facturación** (el certificado puede ser de prueba).
2. En **Caja**, tocar una cuenta: "Boleta" viene marcada. Cobrar y revisar el ticket, el QR y el PDF.
3. Cobrar otra con **Factura** y un RUC mal escrito: avisa y no cobra. Corregirlo y cobrar.
4. En otra factura, escribir el mismo RUC: el nombre se llena solo.
5. Cobrar más de S/ 700 con boleta sin documento: pide identificar al cliente.
6. Cobrar con **Nota de venta** y usar "Dar boleta o factura" en Ventas del turno: el efectivo del turno no cambia.
