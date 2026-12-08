# Sistema Académico IE

Aplicación local en español para administrar matrículas, registrar calificaciones y generar boletines por período. Usa Laravel 13, SQLite, Laravel Breeze con Blade, Tailwind y Alpine, Lucide y Dompdf.

## Puesta en marcha con Herd

Se requiere PHP 8.3 o superior con SQLite, y Node.js 22.12 o superior.

```sh
herd link sistema-ie --isolate=8.3
herd composer install
cp -n .env.example .env
touch database/database.sqlite
herd php artisan key:generate
herd php artisan migrate --seed
npm ci
npm run build
```

Abre [Sistema Académico IE](http://sistema-ie.test). Define el nombre que aparece en el boletín mediante `SCHOOL_NAME` en `.env`. El restablecimiento de contraseña escribe el enlace en el registro local con `MAIL_MAILER=log`. Configura un servicio de correo para entregarlo por email.

## Datos de demostración

| Cuenta | Correo | Acceso |
| --- | --- | --- |
| Coordinación | `admin@ie.test` | Catálogos, profesores, matrículas, carga y consolidados |
| Juan Rivera | `juan@ie.test` | Matemáticas y dirección del grupo 1001 |
| Laura Mendoza | `laura@ie.test` | Humanidades y dirección de grupo |
| Camila Rojas | `camila@ie.test` | Ciencias y dirección de grupo |
| Diego Torres | `diego@ie.test` | Educación física |

Las cuentas de demostración comparten la contraseña `Demo-ie-2026!`. El seeder carga datos ficticios en los entornos `local` y `testing`. El segundo período está abierto. Desde la cuenta de Juan, entra a **Mi grupo**, elige **1001** y descarga un boletín individual o el PDF de todo el grupo.

## Criterios académicos

- Cada materia puede tener un docente asignado por grupo. La materia debe pertenecer al plan del grado.
- Solo se editan notas y convivencia en el período abierto del año vigente. Los períodos previos se pueden consultar y exportar.
- El promedio del boletín es la media aritmética de las materias calificadas en el período, redondeada a un decimal. El puesto se calcula para estudiantes con todas las materias calificadas. Los empates comparten puesto y dejan el salto correspondiente.
- Las fallas y la valoración de convivencia se muestran para el período seleccionado. La convivencia no afecta el promedio académico.
- Abrir otro período cierra el que estaba abierto para ese año. Los pesos de los cuatro períodos deben sumar 100 %.

## Verificación

```sh
herd php artisan test --compact
npm run build
```

`herd php artisan migrate:fresh --seed` elimina todas las tablas y repone los datos de demostración. Úsalo solo en una base local desechable.

## Auditoría y trazabilidad

Actualiza una instalación existente con `herd php artisan migrate --no-interaction`. La migración agrega el historial y campos de control a SQLite. Las calificaciones, matrículas y demás registros existentes se conservan. El historial empieza al aplicar la migración. Para marcar cierres anteriores se usan indicios disponibles, como resultados registrados en períodos inactivos o períodos anteriores al que está abierto. La marca inferida indica cuándo se aplicó la migración, pues la base previa carecía de la fecha efectiva de esos cierres.

Entra como administrador activo y abre **Auditoría y trazabilidad**. Filtra por responsable, fechas, entidad, acción, grupo o período. Abre **Antes y después** para ver los campos que cambiaron, **Ver operación** o el enlace de lote para seguir la misma correlación y **Exportar CSV** para descargar el resultado filtrado. Desde **Consolidados**, cada nota enlaza a su propio historial. Las fechas de consulta siguen la zona horaria institucional y las del CSV se expresan en UTC.

- El cierre del período consolida sus resultados. El cierre del año también consolida su período abierto. Cualquier corrección posterior de resultados consolidados y toda reapertura de un período requieren un motivo.
- Las planillas verifican la revisión de cada fila. Si una revisión quedó obsoleta, se rechaza el envío completo y se conservan los cambios que ya estaban guardados. Los formularios administrativos también verifican la versión de los registros que cargaron.
- SQLite registra los cambios efectivos en la misma transacción que la operación, incluidas escrituras masivas, cierres automáticos y cambios directos de rol. Las escrituras desde la aplicación conservan el ID y el nombre histórico del responsable. Las operaciones sin un usuario de aplicación identificado figuran como **Sistema**.
- El historial omite contraseñas, credenciales, tokens de sesión, direcciones IP y datos de contacto. Los motivos y observaciones académicas forman parte del historial. Evita introducir credenciales o información ajena al trámite en esos campos.
- La dirección de grupo y el rol de cuenta se auditan según el modelo vigente. El sistema todavía carece de un flujo de promoción estudiantil y de un catálogo independiente de permisos.

La auditoría es de solo lectura en la aplicación y SQLite rechaza las actualizaciones y eliminaciones ordinarias del historial. Esto **no garantiza inmutabilidad absoluta** frente a administradores con acceso directo a la base, que pueden alterar el esquema o sustituir el archivo.
