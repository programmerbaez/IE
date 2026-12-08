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
- Solo se editan notas y convivencia en el período abierto de un año habilitado para edición. Los períodos previos se pueden consultar y exportar.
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
- La dirección de grupo, los roles, la reapertura excepcional, las decisiones anuales y las matrículas por promoción quedan auditadas. El permiso de reapertura se administra desde la consola.

La auditoría es de solo lectura en la aplicación y SQLite rechaza las actualizaciones y eliminaciones ordinarias del historial. Esto **no garantiza inmutabilidad absoluta** frente a administradores con acceso directo a la base, que pueden alterar el esquema o sustituir el archivo.

## Resultados definitivos, cierre y promoción

Actualiza la instalación con `herd php artisan migrate --no-interaction`. El módulo está en **Cierre y promoción**. El catálogo **Plan de estudios** guarda un plan por año y grado, con nombre de materia, área e intensidad propios. Los planes anteriores se reconstruyen con el catálogo disponible y las materias que aparecen en la carga o en las notas. Si faltan horas históricas se muestran pendientes de confirmar. Los nombres y las horas que ya habían cambiado antes de la migración no pueden reconstruirse con certeza.

1. Elige el año y define sus **Criterios**. Configura la nota mínima, los decimales oficiales, los umbrales de desempeño, el máximo de materias no aprobadas y, si corresponde, los mínimos por área, el promedio anual mínimo, el máximo anual de fallas y la política de recuperación. Un área se evalúa en los grados que la cursan. El máximo de fallas se aplica a cifras completas de una misma fuente durante todo el año. Los reportes de asistencia calculan porcentajes sobre jornadas o clases abiertas en el sistema.
2. Revisa **Resultados definitivos**. Se multiplican las notas de los cuatro períodos por sus pesos. El resultado bruto conserva hasta tres decimales y la nota oficial se redondea al alza en el punto medio con la precisión configurada. La aprobación usa esa nota oficial. El promedio anual es la media simple de las definitivas oficiales, con el mismo redondeo. Una nota ausente deja el resultado pendiente.
3. En **Recuperaciones**, coordinación registra cada intento y el sistema conserva la nota original, el docente asignado, la fecha y la observación. La política anual determina si aplica la mejor nota, el último intento o la mejora hasta el mínimo. Si cambia la definitiva original, el intento anterior queda en el historial y el cálculo requiere una recuperación para la nueva base.
4. Registra las decisiones individuales. Si la política habilita excepciones, coordinación debe justificar cada una y puede consultar las condiciones institucionales en el formulario. En **Cierre académico**, resuelve verificaciones y confirma el cierre. El año puede seguir marcado como vigente, pero queda bloqueado para editar. Cada cierre conserva una edición de notas, criterios y decisiones. P4 muestra el resultado anual consolidado en el boletín. P1 a P3 mantienen su presentación por período.
5. En **Promoción estudiantil**, escoge los grupos del siguiente año disponible, revisa la vista previa y confirma. Los promovidos pasan al grado siguiente; los no promovidos pueden quedar en el mismo grado. Egresados, retirados y casos especiales no generan matrículas por ese flujo. La persona conserva su ID y la matrícula anterior. Reenviar la misma selección no crea duplicados.
6. Abre el **Historial académico** desde **Estudiantes** o desde el nombre en la tabla de resultados. Incluye matrículas retiradas, boletines y ediciones anuales previas aunque se haya reabierto el año.

La reapertura exige un administrador activo con el permiso excepcional y un motivo. El operador de consola puede concederlo o revocarlo de forma auditada:

```sh
herd php artisan ie:permiso-reapertura destinatario@ie.test --por=responsable@ie.test
herd php artisan ie:permiso-reapertura destinatario@ie.test --por=responsable@ie.test --revocar
```

Reabrir mantiene las ediciones y las matrículas ya creadas. Cada período permanece cerrado hasta que coordinación lo reabra. Los cambios posteriores requieren decisiones actualizadas si alteran la evaluación. La aplicación presenta la última edición consolidada para el resultado anual.

## Asistencia escolar

Aplica la migración con `herd php artisan migrate --no-interaction`. Coordinación configura en **Asistencia → Configuración y calendario** el intervalo del período, los días no lectivos, las modalidades de jornada y asignatura, los estados que cuentan como falla y el umbral opcional de ausentismo. Los datos ficticios de una instalación nueva incluyen planillas de ambas modalidades para el grupo 1001 y conservan la fuente manual en sus boletines.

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
