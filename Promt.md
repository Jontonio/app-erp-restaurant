# Sistema SaaS para pollerías y restaurantes (Perú)

Actúa como arquitecto y desarrollador senior. Vamos a construir un sistema web multi-tenant para pollerías, restaurantes, chifas, cevicherías y cafeterías. El rubro se ajusta por configuración, no por código.

El mozo toma el pedido en una tableta, cocina y caja lo reciben al instante, y al cobrar se emite el comprobante y se descuenta el stock. Nadie vuelve a digitar el pedido.

## 1. Forma de trabajo (obligatorio)

1. Antes de programar, entrégame: modelo de datos, estructura de carpetas, plan de la fase 1 y tus dudas. **Espera mi aprobación.**
2. Desarrolla módulo por módulo: migraciones, modelos, servicios, componentes Livewire, vistas, rutas, seeders y pruebas.
3. Entrega archivos completos con su ruta (no fragmentos) y los comandos listos para pegar.
4. Al terminar cada módulo, ejecuta las pruebas y dime cómo probarlo a mano.
5. Si un requisito es ambiguo o contradictorio, pregunta. No inventes reglas tributarias.

## 2. Stack

- Laravel 13, Livewire, Alpine.js, Tailwind CSS, MySQL.
- Laravel Reverb para tiempo real, colas para envíos e impresión.
- PWA instalable para tabletas Android con Chrome. El carrito vive en la tableta (Alpine.js).
- Ticketeras térmicas de 80 mm, con un pequeño agente de impresión en el local.
- Interfaz en español, soles (S/), zona horaria America/Lima.

## 3. Multi-tenant (desde la fase 1)

- Jerarquía: plataforma > empresa (tenant) > locales > cajas.
- Una sola base de datos, con `empresa_id` en toda tabla de cliente y `local_id` donde corresponda.
- Aislamiento por trait con global scope, políticas de acceso e índices únicos que incluyan `empresa_id`.
- Separar por empresa también archivos, caché, colas y canales de Reverb.
- Pruebas automáticas que demuestren que una empresa no puede ver ni modificar datos de otra.
- Por empresa: RUC, razón social, logo, rubro, régimen de IGV, certificado digital y credenciales SOL (cifrados).
- Por local: series, carta y precios, stock, mesas, estaciones e impresoras.
- Panel de superadministrador: alta de empresas, planes, suscripciones, pagos y suspensión.

## 4. Roles

| Rol | Puede | No puede |
|---|---|---|
| Superadministrador | Gestionar empresas y planes | - |
| Dueño | Todo en su empresa | Borrar la auditoría |
| Administrador de local | Carta, precios, stock, usuarios, autorizaciones, reportes | Configurar otros locales |
| Mozo | Mesas, pedidos, pedir la cuenta | Cobrar, anular platos enviados, cambiar precios |
| Cocina / horno / bar | Ver sus comandas, marcar estados y agotados | Ver precios o ventas |
| Cajero | Cobrar, dividir cuenta, emitir, abrir y cerrar su caja | Anular comprobantes sin autorización |
| Almacenero | Compras, mermas, conteos | Ver la caja |

El personal del local entra con PIN propio en un equipo previamente vinculado a ese local. Dueños y administradores entran con correo y contraseña.

## 5. Módulos

### Carta
- Categorías, platos, bebidas, combos, foto, precio, descripción y estado.
- Variantes (1/4, 1/2, entero), opciones obligatorias (pecho o pierna), extras con costo y notas a cocina.
- Cada producto indica su estación: cocina, horno, parrilla o bar.
- Cambios visibles en todas las tabletas sin reiniciar.
- Precios distintos para salón, llevar y delivery; promociones por día u hora.
- Importación desde Excel y plantillas iniciales por rubro.
- Sinónimos y nombre corto por producto.

### Mesas y pedidos
- Plano por salones: libre, ocupada, por cobrar. Cambiar y unir mesas.
- Carrito visible con total; agregar platos a una cuenta abierta.
- Buscador que tolera errores de escritura y usa sinónimos.
- Para llevar y delivery propio con cliente, dirección y repartidor.
- Si se corta la red, la tableta conserva el pedido y no lo duplica al reenviar (clave de idempotencia).

### Cocina
- Cada estación recibe solo sus platos, en pantalla o ticketera (impresión de respaldo).
- Estados: pendiente, en preparación, listo. Aviso al mozo.
- Tiempo de espera y resaltado de demorados.
- Marcar plato agotado para todo el local.

### Caja
- Apertura y cierre por turno, monto inicial, arqueo y diferencias.
- Efectivo, tarjeta, Yape, Plin y pago mixto.
- Dividir cuenta por persona, plato o monto.
- Descuentos con límite por rol, gastos menores y retiros.

### Reportes
- Ventas por día, turno, mozo, producto y medio de pago.
- Anulaciones, descuentos y diferencias de caja por usuario.
- Comprobantes emitidos, aceptados, rechazados y pendientes; exportables para el contador.
- Stock, mermas y sobrantes del día.

## 6. Stock (muy importante)

No obligar a tener recetas. **Cada producto elige su tipo de control:**

| Tipo | Uso | Funcionamiento |
|---|---|---|
| `porcion_dia` | Menú, seco, ceviche, chaufa | Se registra al inicio del día cuántos platos hay; cada venta resta 1. Permite ampliar la producción durante el día |
| `fraccion` | Pollo a la brasa | Se cuenta en octavos enteros: 1 pollo = 8, 1/2 = 4, 1/4 = 2 |
| `unidad` | Gaseosas, cervezas, postres | Entra por compra y sale por venta |
| `receta` | Opcional | Descuenta insumos y subrecetas, con conversión de unidades |
| `sin_control` | Cremas, infusiones | No descuenta |

Reglas:
1. Al enviar la comanda se **reserva** el stock, con bloqueo en base de datos para que dos mozos no vendan el último.
2. Al pasar a preparación, la reserva pasa a **consumo**. Los productos que no van a cocina (bebidas) se consumen al enviarse.
3. Anular antes de preparar libera la reserva. Anular después se registra como merma, con motivo.
4. Stock disponible en 0 marca el producto como agotado en todas las tabletas.
5. Los combos descuentan cada componente según su tipo.
6. Al cierre del día, los sobrantes de `porcion_dia` y `fraccion` se registran como merma, comida del personal o saldo para el día siguiente.
7. Insumos sin receta (arroz, papa, aceite): consumo = stock inicial + compras - conteo final.
8. El stock nunca se edita directamente: todo es un movimiento con usuario, fecha y motivo (kardex).
9. Compras con proveedor, comprobante, cantidades, costos y conversión (saco a kg, caja a unidad). Aviso de stock mínimo.

## 7. Comprobantes y SUNAT

- Documentos: boleta, factura, nota de crédito y nota de venta (interna, no es comprobante de pago; puede convertirse en boleta o factura, y el cierre lista las no convertidas).
- Tasas en tabla `tasas_impuesto` con fecha de inicio y fin, configurables por empresa. **Nunca en el código.**

| Régimen | Hasta 31/12/2026 | 2027 |
|---|---|---|
| Restaurante MYPE que cumple requisitos | 10.5% (8% IGV + 2.5% IPM) | 15% (12% + 3%) |
| General | 18% (15.5% + 2.5%) | 18% (15% + 3%) |

- El régimen de cada empresa lo define su contador. Según la ley vigente, la tasa especial termina en 2027: prever el cambio para 2028.
- Capa de facturación desacoplada (interfaz) con dos implementaciones posibles: Greenter (directo a SUNAT: XML UBL 2.1, firma, CDR) o un proveedor por API. Propón cuál usar primero y por qué.
- Cola con reintentos; la venta no se detiene si SUNAT falla. Alertar antes de que venzan los plazos.
- Resumen diario de boletas, bajas y notas de crédito. Series por local y por caja.
- Identificar al cliente en boletas mayores a S/ 700; búsqueda por DNI o RUC.
- Ticket con QR, o PDF por correo o WhatsApp. Recargo al consumo opcional.
- Verifica plazos y validaciones vigentes en la documentación oficial de SUNAT antes de implementarlos. Probar primero en ambiente beta.

## 8. Requisitos no funcionales

- Pedido visible en cocina y caja en menos de 2 segundos; búsqueda en menos de 1 segundo.
- Un mozo nuevo toma un pedido completo tras 15 minutos de práctica.
- HTTPS, permisos por rol, secretos cifrados.
- Auditoría inalterable de anulaciones, descuentos y cambios de precio.
- Guardar precio, costo y tasa en el detalle al momento de la venta.
- El pedido y el comprobante son registros separados; un comprobante emitido nunca se modifica.
- Transacciones en ventas, caja y stock. Importes en decimal, nunca float.
- Copia de seguridad diaria fuera del servidor y prueba de restauración mensual.

## 9. Fases

| Fase | Entrega | Se acepta cuando |
|---|---|---|
| 1 | Multi-tenant, usuarios, carta, mesas, pedidos, cocina | Un pedido llega a sus estaciones y las pruebas de aislamiento pasan |
| 2 | Caja, stock simple (`porcion_dia`, `fraccion`, `unidad`) y nota de venta | La caja cuadra al céntimo y el stock coincide con el conteo |
| 3 | Boleta, factura, nota de crédito y SUNAT | SUNAT beta acepta un caso de cada documento |
| 4 | Compras, recetas, kardex y reportes | Stock teórico igual al cálculo manual |
| 5 | Piloto en un local real | Siete días sin perder pedidos ni comprobantes |
| 6 | Planes y suscripciones, panel central, traslados entre locales | Dos empresas y dos locales operan aislados |
| 7 | Búsqueda por voz | 9 de cada 10 búsquedas muestran el plato entre 5 opciones |

No se vende ni se usa como sistema de facturación real antes de completar la fase 3.

**Voz (fase 7):** reconocimiento del navegador, traducir "un cuarto" a 1/4, mostrar hasta 5 opciones y que el mozo confirme; nunca agregar solo.

**Fuera de alcance inicial:** pedidos por QR o web, apps de delivery, puntos, predicción de demanda, planilla y contabilidad.

## Primera tarea

Entrega solo lo del punto 1.1 para la fase 1.
