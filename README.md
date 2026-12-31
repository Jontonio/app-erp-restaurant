# ERP para restaurantes

Sistema web en Laravel para pollerías, chifas y restaurantes: carta, ventas, caja y facturación electrónica con SUNAT.
Una sola instalación atiende a varios negocios, con los datos de cada uno separados.

La app Android de pedido y cobro está en otro repositorio, [erp-pos-app](https://github.com/rodolfo-riveros/erp-pos-app), y solo habla con la API de este proyecto.

## Quién usa qué

| Persona | Dónde entra |
| --- | --- |
| Dueño y contador | Panel web, con correo y contraseña |
| Mozo, cajero y dueño | App móvil, con PIN de 4 dígitos |

Esto rige con `MENU_SOLO_APP=true`, que además oculta los módulos que la app no usa (mesas, cocina, almacén y otros). Con `false` se ve el sistema completo.

## Instalar en una PC

Requiere PHP 8.3 o superior, Composer, Node.js y MySQL o MariaDB. En XAMPP, clonar dentro de `htdocs`.

1. Crear la base de datos `erp_central`.
2. `composer run setup`: instala todo, crea `.env` y las tablas. Si MySQL no usa los datos por defecto, corregir `.env` y repetir.
3. En `.env`, poner `MENU_SOLO_APP=true` para trabajar con la app.
4. Cargar los datos de prueba, en este orden:

```sh
php artisan db:seed
php artisan db:seed --class=CartaAppSeeder
php artisan db:seed --class=NegocioDemoSeeder
```

Con XAMPP, el panel abre en `http://localhost/app-erp-restaurant/public`. Las cuentas de prueba están en `database/seeders`; solo sirven en desarrollo.

## Procesos que deben estar corriendo

| Comando | Para qué |
| --- | --- |
| `php artisan reverb:start` | Cambios en vivo |
| `php artisan queue:work` | Envío de comprobantes a SUNAT |
| `php artisan schedule:work` | Reintentos, resumen diario y copias |

Con la app, usar el Apache de XAMPP y no `php artisan serve`: en Windows corta las fotos y la carta.

## Configurar un negocio

- **Gestión > App móvil:** nombre, colores, logo, portada, QR de Yape y Plin, medios de pago y mensaje del ticket.
- **Gestión > Facturación:** RUC, razón social, certificado, clave SOL, series y régimen de IGV.
- **Carta:** platos, precios, fotos y opciones.

Mientras `FACTURACION_PRODUCCION=false`, las boletas y facturas salen marcadas como prueba, sin valor tributario.

## Revisiones

```sh
php artisan test --compact
vendor/bin/pint --dirty
npm run build
```
