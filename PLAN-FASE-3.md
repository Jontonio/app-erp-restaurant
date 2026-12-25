# Fase 3: boleta, factura, nota de crédito y SUNAT

**Se acepta cuando** SUNAT beta acepta un caso de cada documento. Emitir con validez real queda para el piloto (fase 5).

## Módulos
- **14. Datos fiscales.** Hecho. Régimen y tasas, domicilio, certificado y clave SOL cifrados, series por caja.
- **15. Emisión.** Hecho. Base e impuesto al céntimo y XML firmado.
- **16. Caja.** Hecho. Boleta, factura o nota de venta al cobrar; conversión sin volver a cobrar; ticket con QR, PDF y enlace.
- **17. Envío.** Cola con reintentos, resumen diario de boletas y aviso antes de cada vencimiento.
- **18. Correcciones.** Nota de crédito y baja, con autorización y devolución en caja.
- **19. Control.** Aceptados, rechazados y pendientes, Excel para el contador y notas de venta sin convertir.
- **20. Aceptación.** Un caso de cada documento contra SUNAT beta.

## Cómo quedó el módulo 16
- Toda venta conserva su número interno (NV). La boleta o factura se emite en la misma operación: si no se puede emitir, no se cobra nada.
- Se propone boleta solo si la facturación está completa; si falta algo, nota de venta. Un descuento total queda como nota de venta.
- Una venta con boleta o factura no se anula: se corregirá con nota de crédito (módulo 18).
- Mientras `FACTURACION_PRODUCCION` sea `false`, todo comprobante sale marcado como prueba, y la marca queda guardada.
- El QR sigue el anexo VI de la RS 114-2019/SUNAT. El enlace para el cliente va firmado y vence al año.

## Por comprobar antes del módulo 17
- Plazo vigente para enviar boletas y si algún cliente está obligado a usar OSE.
- Que SUNAT beta y Greenter acepten la tasa de 15 % de 2027.
- El contador confirma el régimen y que todo lo que se vende va gravado.

## Guía manual del módulo 16
1. Correr las migraciones. Como dueño, completar **Facturación** (el certificado puede ser de prueba).
2. En **Caja**, tocar una cuenta: "Boleta" viene marcada. Cobrar y revisar el ticket, el QR y el PDF.
3. Cobrar otra con **Factura** y un RUC mal escrito: avisa y no cobra. Corregirlo y cobrar.
4. En otra factura, escribir el mismo RUC: el nombre se llena solo.
5. Cobrar más de S/ 700 con boleta sin documento: pide identificar al cliente.
6. Cobrar con **Nota de venta** y usar "Dar boleta o factura" en Ventas del turno: el efectivo del turno no cambia.
