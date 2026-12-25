# Fase 3: boleta, factura, nota de crédito y SUNAT

**Se acepta cuando** SUNAT beta acepta un caso de cada documento. Emitir con validez real queda para el piloto (fase 5).

## Módulos
- **14. Datos fiscales.** Hecho. Régimen y tasas, domicilio, certificado y clave SOL cifrados, series por caja.
- **15. Emisión.** Hecho. Base e impuesto al céntimo y XML firmado.
- **16. Caja.** Hecho. Boleta, factura o nota de venta al cobrar; conversión sin volver a cobrar; ticket con QR, PDF y enlace.
- **17. Envío.** Hecho. Cola con reintentos, resumen diario de boletas y aviso antes de cada vencimiento.
- **18. Correcciones.** Nota de crédito y baja, con autorización y devolución en caja.
- **19. Control.** Aceptados, rechazados y pendientes, Excel para el contador y notas de venta sin convertir.
- **20. Aceptación.** Un caso de cada documento contra SUNAT beta.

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
- Un rechazo no se reintenta: se corregirá en el módulo 18.
- Greenter no pone la tasa en el resumen y SUNAT beta lo rechaza (error 2992): la agregamos antes de firmar.

| Documento | Último día para enviarlo, contado desde el siguiente al de emisión | Norma |
| --- | --- | --- |
| Factura | 3.er día calendario | RS 097-2012 art. 12.1, texto de la RS 000048-2026 |
| Boleta sola | 5.º día calendario | RS 097-2012 art. 12, texto de la RS 114-2019 |
| Boleta en resumen | 7.º día calendario | RS 097-2012 art. 21, texto de la RS 114-2019 |

**El servidor necesita dos procesos encendidos:** `php artisan queue:work` y `php artisan schedule:run` cada minuto (o `schedule:work`). En desarrollo, `composer run dev` levanta los dos.

## Por comprobar
- El contador confirma el régimen y que todo lo que se vende va gravado.
- Si algún cliente es principal contribuyente con ingresos de 300 UIT o más: la RS 044-2019 lo obliga a usar OSE o SEE-SOL, y este envío directo no le sirve. Falta confirmar si ese monto sigue vigente.
- La consulta de comprobantes sin respuesta solo existe en producción: se comprueba en el piloto.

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
