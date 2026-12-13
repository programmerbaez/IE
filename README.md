# Sistema Académico IE

Aplicación local en español para administrar matrículas, registrar calificaciones y generar boletines por período. Usa Laravel 13, SQLite, Laravel Breeze con Blade, Tailwind y Alpine, Lucide y Dompdf.

## Instalación local

Descarga el ZIP de distribución de IE, extráelo **en una carpeta nueva**, local, privada y con permiso de escritura. Abre una terminal en la carpeta que contiene `artisan`. No necesitas Herd, Docker ni Xcode. El ZIP de código fuente de GitHub, a diferencia del paquete de distribución, requiere compilar el frontend.

1. Instala PHP CLI de 64 bits y [Composer 2](https://getcomposer.org/download/) desde fuentes oficiales para tu sistema y arquitectura. Inclúyelos en `PATH`. La primera instalación necesita acceso a los paquetes de Composer. Los lanzadores no instalan programas del sistema.
2. Ejecuta el instalador de la tabla. Introduce el correo y una contraseña privada del primer administrador (12–72 bytes). Si no hubo terminal interactiva o cancelaste ese paso, ejecuta `php artisan ie:admin-inicial` antes de abrir IE. Solo funciona si no hay usuarios.
3. Ejecuta el inicio y deja esa terminal abierta. Abre [http://127.0.0.1:8000](http://127.0.0.1:8000). Para cerrar, usa Ctrl+C o la orden de detención desde otra terminal.

| Sistema objetivo | Instalar | Iniciar | Detener |
| --- | --- | --- | --- |
| Windows 10/11 x64, PowerShell | `.\install.bat` o `.\install.ps1` | `.\start.bat` | `.\stop.bat` |
| macOS 12+, Intel o Apple Silicon | `sh install.sh` | `sh start.sh` | `sh stop.sh` |
| Linux x64 | `sh install.sh` | `sh start.sh` | `sh stop.sh` |

En Windows usa PHP x64 y el instalador oficial de Composer; revisa `php --ini` para activar extensiones. Si PowerShell restringe scripts, usa `.bat` sin cambiar la política. En macOS usa un PHP compilado para tu versión de macOS y CPU. En Linux instala PHP CLI y módulos desde el gestor de tu distribución. Si el puerto está ocupado, usa `IE_PORT=8080 sh start.sh` o `$env:IE_PORT=8080; .\start.bat` y ajusta `APP_URL` en `.env` si el cambio es permanente.

**Alcance verificado:** macOS Monterey 12.7.6 Intel, PHP 8.3.37, SQLite 3.45.2, Composer 2.10.2, Node 22.21.0 y npm 10.9.4. Se probaron ZIP, instalación con y sin compilación, rutas especiales, reparación y actualización con migración en datos aislados. No se probó el servidor HTTP en ejecución. Windows, Apple Silicon, otras versiones de macOS y Linux no se han validado. **Windows nativo no admite el respaldo POSIX de la fase 01; `update.bat` y `update.ps1` se detienen sin actualizar.** No uses esa plataforma para datos institucionales mientras falte esa garantía.

### Requisitos y diagnóstico

- `php doctor.php --preflight` comprueba requisitos sin abrir la base institucional. `php doctor.php` y `php artisan ie:doctor` comprueban también instalación, clave, SQLite y migraciones. Un error devuelve código distinto de cero. Usa `--dev` para comprobar desarrollo y `--build` para exigir herramientas de compilación.
- Los bloqueos actuales admiten PHP 8.3–8.6. Activa PDO, PDO SQLite, SQLite3 con JSON y SQLite ≥ 3.27, sodium, OpenSSL, Mbstring, DOM, XML, Fileinfo y las extensiones de `composer.lock` indicadas por el diagnóstico. Habilita `proc_open` y `exec` en CLI. Reserva espacio para dependencias y varias copias completas; el umbral de 100 MiB solo detecta discos casi llenos.
- Con los recursos válidos de `public/build` no se necesita Node. Para compilar: Node ≥ 22.12 y npm (preferible Node ≥ 22.13 por `@laravel/multiplex`). El instalador usa `npm ci --include=dev --ignore-scripts` y `npm run build`. `--build` fuerza la recompilación.
- Desarrollo: `composer setup` equivale a instalar con `--dev`, incluye PHPUnit y exige también Zip. Para crear la distribución desde el repositorio usa `npm ci --ignore-scripts`, `npm run build` y `php scripts/package.php ../IE.zip` con Git y Zip. No incluye `.env`, datos, dependencias instaladas ni runtimes. Si distribuyes runtimes por separado, usa los específicos del SO y CPU.

### Instalación nueva y reparación

Se usa `composer install` con el archivo de bloqueo, sin paquetes de desarrollo por defecto. La instalación nueva prepara `.env`, genera una clave aleatoria si falta, crea `database/database.sqlite` y migra sin sembrar datos. Guarda `.env` y `APP_KEY` fuera del equipo de forma segura. Personaliza `SCHOOL_NAME`; `MAIL_MAILER=log` escribe enlaces de recuperación en el registro privado, no envía correo.

Repite el instalador **con la misma versión** para reparar dependencias o recursos ausentes. No migra bases con datos ni reemplaza claves existentes. Ante una clave inválida recupera la original; solo en una instalación realmente nueva deja `APP_KEY=` vacía. Para SQLite personalizada usa `DB_DATABASE` absoluto y existente, sin `DB_URL`. Retira variables externas que sustituyan `.env` y limpia la caché de configuración con la versión original (`php artisan config:clear`).

### Actualización y recuperación

1. Detén el servidor local, trabajadores, cron y cualquier escritor externo. Guarda el código anterior, sus bloqueos, `.env` y la clave. Verifica los requisitos de la nueva distribución en una carpeta aparte con `php doctor.php --preflight`.
2. **Antes de reemplazar el código**, ejecuta `sh update.sh --prepare` en la versión original. Si vienes de la fase 01, copia primero solo `update.sh` y `scripts/{setup,Doctor}.php` del paquete nuevo. Se comprueba el entorno, se activa mantenimiento y se genera y verifica una copia cifrada. Guarda su UUID y una copia del `.ieb` fuera de la instalación.
3. Instala los archivos de la nueva versión sin borrar `.env`, SQLite y sus auxiliares, `storage`, el escudo ni los marcadores de mantenimiento. No copies un `vendor` o `node_modules` ajeno. Sustituye `public/build` completo por el del paquete nuevo o usa `--build` al aplicar desde fuentes.
4. Ejecuta `sh update.sh --apply`. Se instalan dependencias bloqueadas, se migran los datos y se comprueba el resultado con diagnóstico y una nueva copia antes de reabrir. Reinicia los servicios. Sin opciones, `sh update.sh` ejecuta ambos pasos con el código presente: no descarga versiones ni permite preparar con un esquema ya incompatible.

**Si falla**, no borres los marcadores ni abras el servicio. Corrige el problema y repite `--apply` solo si la preparación quedó registrada, la copia sigue disponible y las migraciones son reanudables. Si falló la preparación antes de cambiar código o datos, revisa la causa y usa `php artisan up` únicamente con la versión original comprobada. Si el esquema cambió o hay dudas, conserva intacta la instalación fallida y sigue «Recuperación de la instalación y de APP_KEY» en otro directorio con el **código anterior**, su esquema y clave originales y el UUID previo. Valida los datos antes de cambiar el sitio al directorio recuperado. No basta con volver atrás el código ni se garantiza que `migrate:rollback` recupere datos.

### Despliegue institucional

Usa Nginx o Apache con PHP-FPM, HTTPS y raíz web exclusivamente en `public/`, con rutas de aplicación dirigidas a `public/index.php`. Configura `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` HTTPS, correo y permisos mínimos para `storage`, `bootstrap/cache`, SQLite y su directorio. Usa almacenamiento local POSIX y copias externas probadas. Los lanzadores y `php artisan serve` son solo para desarrollo local.

## Sistema → Copias de seguridad

Solo los administradores activos pueden crear, listar, verificar, descargar, restaurar y eliminar copias. Se requiere PHP de 64 bits con `pdo_sqlite` y `sodium`, SQLite ≥ 3.27 y almacenamiento local POSIX con `flock`, `fsync` y renombrado atómico. Usa la ruta absoluta de SQLite (la predeterminada funciona), sin `DB_URL`, con los discos locales `local` y `public`. Las sesiones deben usar la tabla `sessions` de esa misma conexión o el driver `file`.

### Programación y conservación

- La carpeta inicial es `storage/app/backups/local`. Para usar otro volumen privado, define `IE_BACKUP_ROOT` como ruta absoluta de la raíz en `.env`. El panel elige una subcarpeta; cambiarla no mueve ni borra las anteriores. Usa directorios independientes, sin enlaces ni solapamientos, accesibles solo por el usuario de IE. Nunca publiques esa ruta en el servidor web.
- La programación está desactivada inicialmente. Elige la hora diaria (zona horaria de la aplicación; por defecto 02:00) y cuántas copias válidas conservar (1–365, inicialmente 10). Ejecuta `php artisan schedule:run` cada minuto mediante cron desde el directorio del proyecto, o mantén `php artisan schedule:work` en ejecución. Usa **un solo** planificador. Si el equipo está apagado u ocupado en ese minuto, revisa la salida y crea una copia manual.
- Tras una copia programada correcta se aplica la retención de la carpeta actual. Se ordena por fecha de archivo y UUID, se verifica antes de eliminar y se omiten las copias dañadas. También cuentan las manuales y preventivas. El borrado manual exige escribir `ELIMINAR` y que exista otra copia verificable.
- Descarga periódicamente una copia a un dispositivo desconectado y prueba su restauración en una instalación aislada. Una carpeta en el mismo disco no protege frente a su pérdida.

### Operación desde la terminal

```sh
php artisan ie:backup
php artisan ie:backup:list
php artisan ie:backup:verify UUID
php artisan ie:backup:restore UUID
php artisan ie:backup:prune
```

Sustituye `UUID` por el identificador listado. La restauración pregunta por `RESTAURAR`; `--confirm=RESTAURAR` equivale a dar esa autorización de antemano. **Reemplaza** la información, no la combina. Para conjuntos grandes usa la terminal para evitar límites de tiempo HTTP. Reserva espacio para varias copias completas, los árboles de trabajo y los originales durante el intercambio.

### Contenido y protección

Cada `UUID.ieb` es un flujo binario sin compresión, autenticado y cifrado con libsodium Secretstream XChaCha20-Poly1305. El formato 1 incluye un manifiesto JSON cifrado con UUID, fecha UTC, tipo, versión de IE (`config/backup.php`), última migración y huella del esquema, rutas, tamaños y SHA-256. Límite total: 4 GiB, 10 000 archivos, manifiesto de 4 MiB y rutas de 512 bytes y 32 segmentos. Solo admite archivos regulares de las raíces previstas, sin enlaces, rutas absolutas, duplicados ni recorrido hacia directorios superiores.

La captura usa `BEGIN IMMEDIATE` y `VACUUM INTO` en otra conexión, no una copia del archivo WAL activo. Incluye el histórico académico, boletines publicados, auditorías, usuarios, autorizaciones, adjuntos y documentos de `storage/app/private`, recursos de `storage/app/public`, nombre y escudo institucional. Se comprueban adjuntos referenciados, `integrity_check` y `foreign_key_check`. No se respalda código, dependencias, `.env`, cachés, temporales, sesiones, tokens de recuperación o de «recordarme», ni trabajos de cola. Los futuros documentos deben persistirse en el disco privado mediante operaciones coordinadas con IE.

### Recuperación de la instalación y de APP_KEY

1. **Antes de un incidente**, guarda el valor completo de `APP_KEY` (incluido el prefijo `base64:` si existe) en una bóveda cifrada sin conexión, separada de los `.ieb`, con acceso restringido y una segunda copia custodiada. La clave de cifrado se deriva con HKDF-SHA256 y contexto `ie-backup-v1`. Sin la clave original no hay recuperación. No la pases como argumento, no la publiques en registros, ni la incluyas en el respaldo.
2. En un **equipo de recuperación aislado**, instala la misma versión de IE y sus dependencias. Configura la clave custodiada directamente en el `.env` privado de la instalación nueva antes de iniciar IE. No ejecutes `key:generate` ni cambies la clave de una instalación activa. Crea una SQLite vacía solo en la instalación nueva y ejecuta `php artisan migrate` sin datos de demostración. Las migraciones, huella del esquema y versión de IE deben coincidir. Para actualizar, recupera primero la versión de origen.
3. Coloca `UUID.ieb` con su nombre original y permisos `0600` en la subcarpeta seleccionada. Verifica y prepara la restauración. Se crea una copia previa y una confirmación de un solo uso válida por 15 minutos; una nueva preparación sustituye la anterior. Al confirmar se vuelve a verificar y se guarda otra copia del estado más reciente.
4. Detén workers, consolas persistentes y cualquier escritor externo antes de operar. El bloqueo local de IE impide solapar solicitudes y comandos protegidos; durante la operación exclusiva el sitio responde 503. No coordina procesos ajenos a IE ni múltiples servidores. El instalador prepara destinos hermanos, sincroniza WAL, intercambia datos, verifica la instalación y revierte si falla. Inicia sesión de nuevo y comprueba notas, boletines, adjuntos y permisos antes de habilitar el servicio.
5. Si se corta el proceso y queda `storage/app/backup-control/restore.json`, no lo borres ni cambies las rutas. Corrige cualquier problema de espacio o permisos y ejecuta `php artisan ie:backup:recover`. Revierte un intercambio incompleto o termina la limpieza si ya estaba confirmado. Revisa `storage/app/backup-control/operations.jsonl`, independiente de SQLite, y la auditoría administrativa. Solo tras resolver el incidente elimina directorios `work-*` o `.ieb.part` huérfanos, sin operaciones en curso.

El directorio de control conserva la programación y el registro operativo locales, no reemplazados por la copia. Tras restaurar, `backup-control/institution` tiene prioridad sobre `SCHOOL_NAME` y `SCHOOL_LOGO`; para volver a `.env`, retira ese subdirectorio con el sitio detenido, después de guardar el escudo y el nombre.

## Datos de demostración

Estas cuentas solo existen al ejecutar `php artisan db:seed` en una instalación de prueba desechable. El instalador no las crea.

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
- Solo se editan notas y convivencia en el período abierto de un año habilitado para edición. Los períodos previos se pueden consultar y exportar.
- El promedio del boletín es la media aritmética de las materias calificadas en el período, redondeada a un decimal. El puesto se calcula para estudiantes con todas las materias calificadas. Los empates comparten puesto y dejan el salto correspondiente.
- Las fallas y la valoración de convivencia se muestran para el período seleccionado. La convivencia no afecta el promedio académico.
- Abrir otro período cierra el que estaba abierto para ese año. Los pesos de los cuatro períodos deben sumar 100 %.

## Verificación

```sh
php artisan test --compact
npm run build
```

`php artisan migrate:fresh --seed` elimina todas las tablas y repone los datos de demostración. Úsalo solo en una base local desechable.

## Auditoría y trazabilidad

La actualización agrega el historial y campos de control a SQLite. Las calificaciones, matrículas y demás registros existentes se conservan. El historial empieza al aplicar la migración. Para marcar cierres anteriores se usan indicios disponibles, como resultados registrados en períodos inactivos o períodos anteriores al que está abierto. La marca inferida indica cuándo se aplicó la migración, pues la base previa carecía de la fecha efectiva de esos cierres.

Entra como administrador activo y abre **Auditoría y trazabilidad**. Filtra por responsable, fechas, entidad, acción, grupo o período. Abre **Antes y después** para ver los campos que cambiaron, **Ver operación** o el enlace de lote para seguir la misma correlación y **Exportar CSV** para descargar el resultado filtrado. Desde **Consolidados**, cada nota enlaza a su propio historial. Las fechas de consulta siguen la zona horaria institucional y las del CSV se expresan en UTC.

- El cierre del período consolida sus resultados. El cierre del año también consolida su período abierto. Cualquier corrección posterior de resultados consolidados y toda reapertura de un período requieren un motivo.
- Las planillas verifican la revisión de cada fila. Si una revisión quedó obsoleta, se rechaza el envío completo y se conservan los cambios que ya estaban guardados. Los formularios administrativos también verifican la versión de los registros que cargaron.
- SQLite registra los cambios efectivos en la misma transacción que la operación, incluidas escrituras masivas, cierres automáticos y cambios directos de rol. Las escrituras desde la aplicación conservan el ID y el nombre histórico del responsable. Las operaciones sin un usuario de aplicación identificado figuran como **Sistema**.
- El historial omite contraseñas, credenciales, tokens de sesión, direcciones IP y datos de contacto. Los motivos y observaciones académicas forman parte del historial. Evita introducir credenciales o información ajena al trámite en esos campos.
- La dirección de grupo, los roles, la reapertura excepcional, las decisiones anuales y las matrículas por promoción quedan auditadas. El permiso de reapertura se administra desde la consola.

La auditoría es de solo lectura en la aplicación y SQLite rechaza las actualizaciones y eliminaciones ordinarias del historial. Esto **no garantiza inmutabilidad absoluta** frente a administradores con acceso directo a la base, que pueden alterar el esquema o sustituir el archivo.

## Resultados definitivos, cierre y promoción

El módulo está en **Cierre y promoción**. El catálogo **Plan de estudios** guarda un plan por año y grado, con nombre de materia, área e intensidad propios. Los planes anteriores se reconstruyen con el catálogo disponible y las materias que aparecen en la carga o en las notas. Si faltan horas históricas se muestran pendientes de confirmar. Los nombres y las horas que ya habían cambiado antes de la migración no pueden reconstruirse con certeza.

1. Elige el año y define sus **Criterios**. Configura la nota mínima, los decimales oficiales, los umbrales de desempeño, el máximo de materias no aprobadas y, si corresponde, los mínimos por área, el promedio anual mínimo, el máximo anual de fallas y la política de recuperación. Un área se evalúa en los grados que la cursan. El máximo de fallas se aplica a cifras completas de una misma fuente durante todo el año. Los reportes de asistencia calculan porcentajes sobre jornadas o clases abiertas en el sistema.
2. Revisa **Resultados definitivos**. Se multiplican las notas de los cuatro períodos por sus pesos. El resultado bruto conserva hasta tres decimales y la nota oficial se redondea al alza en el punto medio con la precisión configurada. La aprobación usa esa nota oficial. El promedio anual es la media simple de las definitivas oficiales, con el mismo redondeo. Una nota ausente deja el resultado pendiente.
3. En **Recuperaciones**, coordinación registra cada intento y el sistema conserva la nota original, el docente asignado, la fecha y la observación. La política anual determina si aplica la mejor nota, el último intento o la mejora hasta el mínimo. Si cambia la definitiva original, el intento anterior queda en el historial y el cálculo requiere una recuperación para la nueva base.
4. Registra las decisiones individuales. Si la política habilita excepciones, coordinación debe justificar cada una y puede consultar las condiciones institucionales en el formulario. En **Cierre académico**, resuelve verificaciones y confirma el cierre. El año puede seguir marcado como vigente, pero queda bloqueado para editar. Cada cierre conserva una edición de notas, criterios y decisiones. P4 muestra el resultado anual consolidado en el boletín. P1 a P3 mantienen su presentación por período.
5. En **Promoción estudiantil**, escoge los grupos del siguiente año disponible, revisa la vista previa y confirma. Los promovidos pasan al grado siguiente; los no promovidos pueden quedar en el mismo grado. Egresados, retirados y casos especiales no generan matrículas por ese flujo. La persona conserva su ID y la matrícula anterior. Reenviar la misma selección no crea duplicados.
6. Abre el **Historial académico** desde **Estudiantes** o desde el nombre en la tabla de resultados. Incluye matrículas retiradas, boletines y ediciones anuales previas aunque se haya reabierto el año.

La reapertura exige un administrador activo con el permiso excepcional y un motivo. El operador de consola puede concederlo o revocarlo de forma auditada:

```sh
php artisan ie:permiso-reapertura destinatario@ie.test --por=responsable@ie.test
php artisan ie:permiso-reapertura destinatario@ie.test --por=responsable@ie.test --revocar
```

Reabrir mantiene las ediciones y las matrículas ya creadas. Cada período permanece cerrado hasta que coordinación lo reabra. Los cambios posteriores requieren decisiones actualizadas si alteran la evaluación. La aplicación presenta la última edición consolidada para el resultado anual.

## Asistencia escolar

Coordinación configura en **Asistencia → Configuración y calendario** el intervalo del período, los días no lectivos, las modalidades de jornada y asignatura, los estados que cuentan como falla y el umbral opcional de ausentismo. Los datos ficticios de demostración incluyen planillas de ambas modalidades para el grupo 1001 y conservan la fuente manual en sus boletines.

- Abre el grupo, selecciona fecha, modalidad o asignatura y bloque, y registra la asistencia. Puedes marcar presentes en lote, cambiar excepciones y guardar por fila o en conjunto. Las correcciones requieren motivo y quedan auditadas.
- Los reportes permiten consultar una fecha, un estudiante, un período o el grupo durante el año. El denominador son los bloques de clase o las jornadas abiertos en el sistema, excluidos los días no lectivos. No hay un horario automático que permita detectar sesiones nunca abiertas. Un bloque representa una clase o jornada y no se convierte en horas. Los porcentajes y alertas se omiten con registros pendientes o sin denominador.
- Cada período tiene una sola fuente oficial. **Fallas manuales** conserva las notas históricas, **Clases** calcula fallas por asignatura y **Jornadas** muestra un total separado. Los ajustes excepcionales se auditan y no modifican los valores manuales ni las marcas originales. El criterio anual de máximo de fallas requiere una fuente uniforme y cifras completas.
- Coordinación y los directores registran justificaciones para sus grupos. La aprobación de coordinación cambia la clasificación efectiva de una ausencia sin alterar la marca original. Los adjuntos opcionales se guardan en el disco privado y su descarga requiere una cuenta activa de coordinación.
- Los períodos y años cerrados requieren la reapertura por los mecanismos académicos existentes. Antes de la migración no se guardaban intervalos de pertenencia. Se habilitó el registro retroactivo de cada matrícula activa desde su última fecha registrada, sin atribuir asistencia a grupos anteriores inciertos. Los cambios de grupo y retiros posteriores dejan intervalos consultables.

## Horarios escolares

Abre **Horarios → Configuración del año** para definir jornadas, días lectivos, intervalos, recreos, aulas y disponibilidad. Cada aula es de uso exclusivo durante el intervalo de una clase y puede reservarse para un grupo. Una ventana docente bloqueada prevalece sobre la disponible. Los bloques y las aulas se crean como referencias estables. Para cambiar una estructura usada, crea otra jornada, otros bloques o aulas y úsalos en un nuevo borrador.

1. Crea un borrador para el año y el intervalo de vigencia. Define los minutos que representa una hora del plan anual. Puedes copiar otra versión del mismo año si su carga y referencias siguen siendo compatibles.
2. Filtra por grupo, jornada, docente o aula. Agrega, mueve o retira clases mediante el calendario o sus formularios. Arrastra una clase a otro día para conservar su bloque o a otra tarjeta para usar su bloque. El servidor comprueba los cruces por intervalos y marca los conflictos del borrador. La tabla de carga muestra minutos pendientes y materias sin docente asignado.
3. El asistente agrega clases al borrador dentro de la jornada seleccionada. Prioriza repartir las clases de una materia y agrupar sesiones cercanas. Busca aulas compatibles cuando están disponibles. Puede devolver una propuesta parcial. La búsqueda se detiene tras 600 ms, 12 000 evaluaciones de horario o 500 clases nuevas, según el primer límite alcanzado.
4. Revisa y confirma la publicación cuando cuadre toda la carga. Una revisión con vigencia futura puede reemplazar la anterior desde su fecha inicial. Se conserva la parte anterior de su vigencia y su historial. Las sustituciones y cancelaciones requieren motivo y se aplican por fecha. Las planillas de asistencia existentes impiden modificar la clase correspondiente.
5. En **Asistencia**, consulta las clases del día desde el grupo. El responsable de la clase, incluido un sustituto autorizado, puede abrir la planilla vinculada. Las clases canceladas no admiten registro. El horario facilita abrir planillas, pero no contabiliza como registradas las clases cuya asistencia nadie abrió.

El calendario admite horas semanales de distinta duración y no impone una jornada institucional. Los borradores y la configuración son de coordinación. Los docentes consultan sus clases y grupos autorizados; el PDF usa el mismo alcance de consulta. Las referencias conservan sus identificadores históricos, aunque los nombres de los catálogos puedan cambiar.

## Estadísticas y seguimiento

Coordinación encuentra los indicadores en **Inicio** y **Estadísticas**. Docencia abre **Estadísticas** para consultar únicamente sus asignaciones. Los filtros combinan año, período, grado, grupo, asignatura, área, docente y estado de matrícula. El filtro de docente está disponible para coordinación. Los consolidados PDF y CSV excluyen nombres; el reporte explícito de seguimiento incluye los estudiantes autorizados. El PDF de seguimiento muestra hasta 250 alertas; el CSV entrega el conjunto filtrado.

| Indicador | Cálculo y tratamiento de faltantes |
| --- | --- |
| Promedio del período | Suma de notas registradas dividida por cantidad registrada. Cada combinación matrícula–asignatura pesa igual. Sin notas se muestra un guion. |
| Aprobación | Notas registradas iguales o superiores al mínimo del año divididas por notas registradas. Sin mínimo o denominador queda sin calcular. |
| Cobertura | Notas registradas divididas por las esperadas para el plan anual y las matrículas filtradas. Docencia solo suma las asignaciones autorizadas. |
| Desempeño | Cantidad de notas registradas por categoría, usando la escala del año o la escala general del portal. |
| Asistencia | Marcas que no cuentan como falla divididas por marcas registradas. Se muestran jornadas y clases por separado. Con sesiones abiertas pendientes, o sin denominador, no se muestra porcentaje. Las fallas manuales se muestran aparte cuando son la fuente oficial. |
| Variación | Media de las diferencias entre la nota actual y la anterior para pares matrícula–asignatura con ambas notas. La gráfica muestra también las coberturas de cada período porque las cohortes registradas pueden diferir. |
| Promoción y definitivas | Se leen de la última edición anual cerrada vigente. Promovidos y egresados se dividen por promovidos, egresados y no promovidos. Los casos especiales y retirados aparecen en el desglose. El promedio y la aprobación definitivos usan las notas y decisiones por asignatura de la edición consolidada. |

Configura las reglas preventivas por año. Se pueden activar notas bajo el mínimo institucional, varias materias no aprobadas, notas pendientes, descenso entre períodos y ausentismo. Una alerta describe su umbral y valor observado; el seguimiento guarda estado, observación y responsable de ese alcance. Los filtros de alcance distintos pueden producir alertas distintas para un mismo estudiante. No se usa caché de indicadores: los datos se recalculan desde SQLite, con agregaciones SQL y paginación de listas individuales.

## Portal estudiantil y de acudientes

Abre **Portal y acudientes** como coordinación. Los contactos históricos se copian a perfiles independientes por estudiante. Sus campos originales se conservan y la migración deja esos perfiles sin cuenta ni acceso. Verifica la identidad y el canal de entrega antes de activar cualquier perfil.

1. Crea o verifica el perfil del acudiente y activa una cuenta con correo institucionalmente verificado. Entrega la contraseña temporal por un canal privado. El portal exige cambiarla en el primer acceso. Para estudiantes, habilita la cuenta desde **Estudiantes**.
2. Vincula el acudiente a cada estudiante con parentesco, tipo principal o secundario, fechas y permisos individuales. Cambia una autorización revocando la anterior y creando otra. Cada petición vuelve a comprobar la vigencia; la revocación se aplica desde la siguiente solicitud, aunque la sesión siga iniciada.
3. Publica por estudiante y período cerrado. Puedes incluir observaciones y un boletín individual. Se guarda una edición de las notas y del PDF para que futuras correcciones internas no cambien lo ya publicado. Las observaciones solo aparecen en la vista con permiso explícito. La copia familiar del PDF omite el número de documento, el puesto y las observaciones, y se limita al período publicado.
4. Publica comunicados para toda la comunidad del portal, grado y año, grupo, estudiante o cuentas específicas. Las notificaciones internas surgen de publicaciones, asistencia, horarios y justificaciones revisadas. La lectura no duplica registros.
5. Con permiso, las familias pueden enviar una solicitud de justificación. Queda pendiente de revisión y conserva el adjunto opcional en el disco privado. Coordinación descarga los adjuntos desde el flujo institucional.

La desactivación, el restablecimiento y la revocación invalidan las sesiones previas mediante una versión de sesión. La recuperación por correo depende de una conexión de correo configurada. Con el modo local de registro, la recuperación del portal se solicita a coordinación. Los horarios muestran siete días de la matrícula activa y las observaciones requieren publicación. La institución debe definir sus procedimientos de verificación, conservación y entrega de credenciales y boletines.

## Portada institucional

Configura `SCHOOL_NAME` en `.env`. Para mostrar un logotipo propio, coloca el archivo en `public/` y define `SCHOOL_LOGO` como ruta relativa, por ejemplo `images/escudo.svg`. La portada usa un icono de IE cuando el archivo falta. El selector de apariencia conserva la preferencia de este navegador y solo se aplica a la portada. Las cinco vistas del ejemplo usan datos ficticios y funcionan mediante enlaces cuando JavaScript está deshabilitado.
