# Bot de turnos (demo)

Asistente de turnos por chat para un centro de rehabilitación. PHP 8.1+, sin dependencias. Funciona con la API de Claude (por defecto en el ejemplo de configuración) o con la de Gemini.

## Instalación en Hostinger
1. Creá una clave en la Claude Console (platform.claude.com → API keys), o en Google AI Studio si vas a usar Gemini.
2. En hPanel → Administrador de archivos, subí la carpeta `turnos-bot` dentro de `public_html` de un dominio o subdominio. Revisá que se haya subido también `.htaccess` (es un archivo oculto).
3. Copiá `config.local.example.php` como `config.local.php` y completá `anthropic_api_key` (o `gemini_api_key` con `'proveedor' => 'gemini'`) y `diag_token`.
4. Abrí `https://TU-DOMINIO/turnos-bot/diagnostico.php?t=TU_TOKEN`. Tiene que quedar todo en verde.
5. El chat está en `https://TU-DOMINIO/turnos-bot/`.

## Actualizar a una versión nueva
El servidor trae el código desde este repositorio (Git de Hostinger, rama `main`). `config.local.php` y `data/` no están en el repositorio, así que una actualización no los toca.

## Cambiar de negocio
Editá `app/centro.json`: nombre, servicios (duraciones múltiplo de 15 minutos), profesionales con su agenda, horario de recepción, feriados, obras sociales y políticas. El diagnóstico avisa si quedó algo mal armado.

### Plan Consultorio: sin pase a recepción
Agregá `"derivacion_recepcion": false` (sin comillas en `false`) en `app/centro.json`. El bot deja de ofrecer el pase a recepción y, si piden hablar con una persona, da el teléfono de `telefono_recepcion`. Si la opción no está o es `true`, funciona como en el plan Centro.

## Cambiar de modelo
En `config.local.php`, `'proveedor' => 'anthropic'` usa Claude y `'proveedor' => 'gemini'` usa Gemini. El bot, la agenda y la base no cambian: `app/Claude.php` traduce el historial al formato de Claude y la respuesta de vuelta. Una conversación empezada con un modelo puede seguir con el otro.

## Pruebas
`php tests/prueba_parte1.php`, `php tests/prueba_agenda.php` y `php tests/prueba_claude.php` corren sin gastar cupo: usan un Gemini y un Claude de mentira y un reloj fijo.

## Datos
Por defecto, Anthropic no usa lo que se envía por la API para entrenar sus modelos. Con la clave del nivel gratuito de Gemini, Google puede usar lo que se envía para mejorar sus productos. Sirve para la demo con datos ficticios; con pacientes reales va el nivel pago.
