# Changelog

## 2.3.0 — 2026-12-02

- Regla de precio por categorías: además de «todo el catálogo», cada categoría puede llevar su propio % y su importe fijo. Se elige en un árbol con las categorías principales y sus subcategorías, cada una con su regla y sin heredar la de su madre.
- Cuenta la categoría por defecto del producto. Si su categoría no tiene regla, el producto pasa con el precio de la principal tal cual, sin redondeo. El redondeo sigue siendo uno para toda la regla.
- Funciona igual si la regla la pone la principal (con las categorías de la principal) o la hija (con las suyas).
- Nuevo interruptor «El importe fijo lleva IVA»: «+2 € con IVA» se convierte a sin IVA con el IVA de cada producto en la hija.
- Al cambiar la regla de unas categorías solo se reenvían sus productos, no todo el catálogo.
- Hay que tener la 2.3.0 en la principal y en las hijas.

## 2.2.1 — 2026-11-30

- «Productos sin pareja»: nuevo filtro por activos o no activos, y en cada producto un enlace a su ficha en el back-office de la hija y otro a su página en la tienda. El CSV también los lleva.
- El enlace a la ficha funciona igual en PrestaShop 1.7, 8 y 9. Si no has entrado en la hija, primero te pide iniciar sesión.
- Si aún no sale el enlace a la ficha, entra una vez en el back-office de la hija con esta versión: así el módulo aprende la dirección de su back-office.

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
