=== Aligera ===
Contributors: aligera
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.3
License: GPLv2 or later

Comprime, redimensiona y convierte las imágenes a WebP y AVIF en tu servidor. Encuentra fotos repetidas o sin uso.

== Description ==

Aligera trabaja en el propio hosting. No pide cuenta ni cuota.

* Comprime sin cambiar el aspecto, con el nivel Inteligente.
* Baja la resolución de las fotos enormes.
* Crea WebP y AVIF y los sirve a quien visita la tienda.
* Optimiza al subir y también toda la biblioteca, por lotes.
* Guarda una copia para restaurar la original.
* Quita los datos EXIF.
* Busca fotos repetidas y fotos que no se usan, y las deja en una papelera recuperable.

== Installation ==

1. Comprime la carpeta `aligera` en un zip, o usa el archivo `aligera.zip`.
2. En WordPress ve a Plugins → Añadir nuevo → Subir plugin.
3. Activa Aligera.
4. Abre el menú Aligera. La primera vez no comprime ni cambia la tienda: enciende cada opción en Ajustes.
5. En «Sin uso y repetidas», pulsa «Buscar fotos». Si la búsqueda no cubre todas las fuentes, no ofrece nada para apartar.

Hace falta Imagick o GD. AVIF solo se crea si el servidor lo permite. Si no, se usa WebP.

== Frequently Asked Questions ==

= ¿La tienda se va a ver distinta? =

No. El nivel Inteligente mantiene el aspecto y baja el peso. El navegador elige AVIF o WebP, y si no puede, usa la foto original ya comprimida.

= ¿Puedo deshacer? =

Sí. «Restaurar original» vuelve a la copia guardada antes de comprimir. Apartar una foto conserva su ficha y su dirección; «Devolver» la deja otra vez en su sitio. Desinstalar no borra esas copias ni el índice de la papelera.

= ¿Dónde quedan los archivos privados? =

En `wp-content/uploads/aligera-backup` y `wp-content/uploads/aligera-cuarentena`. Esas carpetas no se borran al desinstalar.

== Changelog ==

= 1.0.3 =
Si aparece una miniatura después del primer respaldo, también se copia antes de tocarla. La restauración se detiene cuando otra imagen ocupa esa ruta. Dos operaciones no pueden escribir la misma foto a la vez.

= 1.0.1 =
La conversión ya no pisa otra foto con el mismo nombre. La papelera conserva la misma ficha. Si la búsqueda no cubre todas las fuentes, no marca nada como sin uso. No se comprime nada si la copia de seguridad no queda verificada. Al instalar, la optimización queda apagada.

= 1.0.0 =
Primera versión.
