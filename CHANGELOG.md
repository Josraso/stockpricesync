# Changelog

## 2.2.0 — 2026-11-26

- Nueva pestaña «Productos sin pareja» en la principal (y botón «Sin pareja» en cada tienda hija del panel): pide a la hija su catálogo y enseña qué productos no se van a actualizar y por qué. Por ejemplo, que no existen en la principal, que tienen la referencia repetida, que no tienen referencia ni EAN, o que en una tienda tienen combinaciones y en la otra no.
- Se puede filtrar por motivo y descargar en CSV. No cambia nada en ninguna tienda.
- La hija tiene que tener también la 2.2.0.

## 2.1.0 — 2026-11-26

- Arreglado: cuando en la principal la referencia es de una combinación y en la hija es un producto sin combinaciones, ya no sale «no encontrados en la principal». La principal busca la referencia (o el EAN) también en las combinaciones.
- La hija aplica a ese producto suelto el stock de la combinación y su precio (base + impacto, con la regla de precio que toque), y también sus precios especiales.
- Los productos de la principal sin referencia propia, pero con combinaciones que sí la tienen, ahora también se envían al cambiar el stock o el precio y en «enviar todo».
- Actualizaciones desde el servidor de josra: panel «Actualizaciones» en la configuración y, en PrestaShop 8.1 o superior, en el gestor de módulos.
- Hay que instalar esta versión en la principal y en las hijas.

## 2.0.0

- Versión nueva: cola de envíos, reglas de precio de la principal o de la hija, precios especiales, registros y tarea programada. Se instala encima de la 1.x sin perder tiendas, claves ni ajustes.

## 1.0.0

- Primera versión.
