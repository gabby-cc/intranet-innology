# Intranet Innology Services

## Puesta en marcha (XAMPP)

1. Copia la carpeta en `C:\xampp\htdocs\intranet-innology` y abre `http://localhost/intranet-innology/`.
2. Crea `php/conexion.php` a partir de `php/conexion.example.php` y pon el nombre de tu base. Ese archivo no se sube a Git.
3. En phpMyAdmin (con respaldo antes), ejecuta en orden:
   - `sql/005_permisos_base.sql` → **obligatorio**: da módulos a cada rol. Sin él nadie puede entrar.
   - `sql/004_usuarios_campos.sql` → perfil, módulos y países del consultor, y país del cliente.
   - `sql/006_modulos_restantes.sql` → **obligatorio**: tablas de notificaciones, calendario, documentos y reportes.
     También corrige los acentos dañados (`Administraci?n` → `Administración`); con el nombre dañado nadie tiene
     permisos de administrador.
   - `sql/007_notificaciones_recordatorios.sql` → **obligatorio**: columna `clave` para los recordatorios de
     reuniones y entrevistas (sin ella los recordatorios no se crean; lo demás sigue funcionando).
   - `sql/008_noticias.sql` → **obligatorio**: módulo "Noticias" (se asigna a los roles que tienen Administración)
     y tablas `noticias`, `noticia_modulos`, `noticia_roles` y `noticia_lecturas`.
   - `sql/009_tickets_solicitante.sql` → **obligatorio**: columnas `tickets.solicitante_nombre` e
     `id_empleado_solicitante` (el solicitante de un ticket nuevo es, por defecto, el usuario con sesión activa).
   - Ejecútalos desde phpMyAdmin (pestaña SQL o Importar) para que los acentos lleguen bien. Si usas la consola de
     MySQL, agrega `--default-character-set=utf8mb4`.
   - `sql/010_rh_activo.sql`, `sql/011_asistencia_jcf.sql` y `sql/012_checador_jcf.sql` → **obligatorios** para RH (activo/inactivo,
     asistencia de los JCF e importación del checador).
   - `sql/013_invitaciones_correo.sql` y `sql/014_correo_reuniones.sql` → **obligatorios**: invitaciones por correo de entrevistas y reuniones.
   - `sql/015_redes_sociales_multiples.sql` → **obligatorio** para Comercial: varias redes sociales por cliente y alianza.
   - `sql/016_paises_multiples.sql` → **obligatorio** para Comercial: varios países por cliente y alianza.
   - `sql/017_correos_externos_reuniones.sql` → **obligatorio** para el calendario: invitar por correo a quien no tiene usuario.
   - `sql/018_asignacion_tickets.sql` → **obligatorio** para Tickets: fecha de asignación y conteo de recordatorios de cada ticket.
   - `sql/019_recordatorios_tickets.sql` → horario de los recordatorios de tickets en `configuracion` (sin ella se usan los valores de omisión).
   - `sql/020_bitacora_correos_tickets.sql` → bitácora de los correos de tickets (auditoría y evitar correos repetidos).
   - `sql/021_comentarios_permanentes.sql` → los comentarios de tickets no se pueden editar ni eliminar.
   - `sql/022_personal.sql`, luego `sql/023_migrar_personal.sql`, `sql/024_jcf_liberacion.sql` y luego `sql/025_personal_interno_externo.sql` → **obligatorios**
     para RH: crean "Personal", copian ahí los trainees, los JCF y sus horas, asistencias, entrevistas y documentos, y
     calculan la liberación de los JCF (ver «Personal de RH» abajo).
   - `sql/026_tickets_tecnico_funcional.sql` → **obligatorio**: tipos de ticket Técnico y Funcional con sus campos.
   - `sql/027_huellas_pdf_tickets.sql` → **obligatorio** para el historial en PDF: tabla `huellas_pdf_tickets` (huellas SHA-256).
   - `sql/028_contratos_juridico.sql` → **obligatorio**: el módulo Contratos solo para Administrador y Jurídico.
   - `sql/029_horas_por_turno.sql` → horas al día de cada turno, para la fecha de término de los Trainees.
   - `sql/030_contratos_google_drive.sql` → **obligatorio**: documentos de contratos en Google Drive (sin él no se abren los contratos).
   - Todos se pueden volver a ejecutar sin dañar nada: no borran ni sobrescriben datos.
4. Abre `php/auth/diagnostico.php`: revisa PHP, la base, los permisos, RH y tickets. Corrige lo que salga en rojo.
5. ¿Un usuario no puede entrar? En `diagnostico.php`, abajo, está **«Probar un inicio de sesión»**: escribes el correo y la contraseña y te dice si el
   correo existe, en qué formato está guardada la contraseña, si el estatus permite entrar y si su rol tiene módulos. Con `APP_DEBUG = true`,
   la pantalla de login también muestra el motivo exacto debajo del mensaje.
6. Antes de publicar: borra `php/auth/diagnostico.php` y pon `APP_DEBUG` en `false` en `conexion.php`.

### Contraseñas guardadas

El login reconoce bcrypt (`$2y$`, `$2a$`, `$2b$`), MD5, SHA-1, SHA-256 y texto plano, y las convierte a bcrypt `$2y$` al primer inicio de
sesión. La columna `password` debe medir al menos 60 caracteres (`VARCHAR(255)` recomendado); si es más corta no se convierte.

### ¿Olvidaste tu contraseña?

En el login, el enlace primero pregunta si de verdad se quiere solicitar (por si fue un clic accidental) y luego pide el correo.
`php/auth/recuperar.php` **no cambia la contraseña**: guarda la solicitud en `recuperacion_password` (vigente 7 días) y avisa a
quienes tienen el módulo Administración. La respuesta es la misma exista o no el correo, y si ya hay una solicitud pendiente no se repite.

- El admin ve **🔑 Pidió nueva contraseña** junto al usuario en *Usuarios*; al editarlo aparece el aviso arriba de la contraseña.
  Al guardar con una contraseña nueva, la solicitud queda atendida (y desaparece la marca).
- Aviso en la campana: siempre. **Correo** a los administradores: solo si se llena el SMTP en la tabla `configuracion`
  (`smtp_host`, `smtp_puerto` —465 SSL o 587 STARTTLS—, `smtp_usuario`, `smtp_password`). Con Gmail hay que usar una
  "contraseña de aplicación". Si `smtp_host` está vacío no se envía correo y todo lo demás funciona igual.

### Correos (invitaciones a entrevistas y reuniones)

Para que la intranet pueda enviar correos, copia `php/correo_config.example.php` como `php/correo_config.php` y llénalo (ese archivo
lleva la contraseña y no se sube a Git). Sin él todo funciona, pero al programar una cita avisa que no hay cuenta de correo.
`direccion_empresa` es la dirección que se propone en las citas presenciales. Cada envío queda en `invitaciones_correo`.

**Ticket nuevo:** al crearse un ticket, cada administrador activo (módulo Administración), menos quien lo creó, recibe un correo
con folio, cliente, tipo, prioridad, descripción y un botón que abre el ticket (`intranet.html#ticket=TK-0005`; si no hay sesión,
primero pide entrar). Sale de la cuenta general (Soporte) y después de contestarle a quien lo crea, así no lo hace esperar.
Pon `url_intranet` en `php/correo_config.php` con la dirección que usan los demás (p. ej. `http://192.168.1.50/intranet-innology`);
si se deja vacío, el enlace usa la dirección con la que se abrió la página y `localhost` solo funciona en el servidor.

**Ticket asignado, reasignado o escalado:** solo el consultor que recibe el ticket recibe un correo con los mismos datos y el
enlace (si alguien se lo asigna a sí mismo, no se le manda). Se guarda la fecha y hora de asignación (`tickets.fecha_asignacion`)
y el conteo de recordatorios vuelve a 0 (`recordatorios_enviados`, `fecha_ultimo_recordatorio`). Los avisos siguientes del ticket
salen de `tickets.id_consultor_actual`, así que el consultor anterior ya no los recibe. `escalar.php` acepta `idConsultor`: si es
otra persona, el ticket pasa a ella igual que al asignarlo; si no viene o es el mismo, solo queda registrado el escalamiento.

**Recordatorios de tickets abiertos** (`php/cron/recordatorios_tickets.php`): cada 2 horas **hábiles** se le manda un correo al
consultor actual de cada ticket abierto, contadas desde el último recordatorio o, si no hay, desde la asignación. Solo se cuentan
y se envían de lunes a viernes de 09:00 a 18:00 (America/Mexico_City): un ticket asignado el viernes a las 17:00 recibe su
primer recordatorio el lunes a las 10:00, y uno asignado de noche, a las 11:00 del día hábil siguiente. Se detienen al cerrar el
ticket y empiezan de cero con el consultor nuevo al reasignarlo. Si el correo falla, no se anota y se reintenta en la siguiente vuelta.

- **Horario:** en la tabla `configuracion` (phpMyAdmin): `tickets_recordatorio_horas`, `horario_laboral_dias` (1 = lunes … 7 = domingo),
  `horario_laboral_inicio`, `horario_laboral_fin` (HH:MM) y `timezone`. Un valor mal escrito se cambia por el de omisión y queda en el log.
- **Programarlo** (Programador de tareas de Windows, cada 15 minutos; en una consola como administrador):
  ```
  schtasks /Create /TN "Innology - Recordatorios de tickets" /SC MINUTE /MO 15 /RU SYSTEM ^
    /TR "C:\xampp\php\php.exe C:\xampp\htdocs\intranet-innology\php\cron\recordatorios_tickets.php"
  ```
  MySQL debe estar encendido. Para revisar sin enviar nada: `C:\xampp\php\php.exe php\cron\recordatorios_tickets.php --simular`.
  Desde el navegador responde 403, salvo con el token secreto (ver abajo).
- **En Hostinger** (hPanel → **Avanzado → Cron Jobs**): elige «Personalizado» o «PHP», frecuencia **cada 15 minutos**
  (`*/15 * * * *`) y como comando `php` seguido de la ruta del archivo dentro de tu cuenta. La ruta **no se inventa**: cópiala
  del **Administrador de archivos** (abre `public_html`, entra a la carpeta donde subiste la intranet, luego `php/cron`, y usa la
  ruta completa que muestra hPanel para `recordatorios_tickets.php`). El comando queda así:
  ```
  php <ruta-que-muestra-hPanel>/php/cron/recordatorios_tickets.php
  ```
  Si hPanel solo pide la ruta del archivo PHP (sin `php` delante), pon únicamente la ruta. Para probarlo: en el mismo panel, crea
  primero el cron con `--simular` al final, espera a que corra y revisa la salida («Ver salida» / correo de cron): debe decir
  «… ticket(s) con recordatorio pendiente (simulación, no se envió nada)». Si dice eso, quita `--simular`. Después confirma en
  `bitacora_correos_tickets` que aparecen las filas `recordatorio` con estado `exitoso`.
- **Por web con token secreto** (solo si el servidor no permite cron por consola): en `php/correo_config.php` pon
  `'cron_token' => '…'` (mínimo 32 caracteres; se genera con `php -r "echo bin2hex(random_bytes(32));"`) y llama
  `https://tu-dominio/…/php/cron/recordatorios_tickets.php` con la cabecera `X-Cron-Token: <token>` (o `?token=<token>`).
  Sin token configurado, o con uno equivocado, responde 403. La consola es preferible: el token en la URL puede quedar en los logs.

**Historial del ticket en PDF con huella SHA-256** (`php/tickets/historial_pdf.php`, `sql/027`): en el detalle del ticket,
**«Descargar historial (PDF)»** (cualquiera que pueda ver el ticket) y **«Enviar historial por correo»** (Administración y el
consultor asignado; se elige Administración, el cliente o el consultor). El PDF lleva folio, cliente, tipo, prioridad, estado,
consultor, descripción y campos del tipo, todos los comentarios con autor y fecha/hora, asignaciones y reasignaciones (con
escalamientos), historial de cambios (creación, cambios de estado, soluciones…) y las horas registradas; al pie, la fecha y hora
de generación (America/Mexico_City), quién lo generó y la huella SHA-256. El cliente recibe la versión **sin notas internas** ni
observaciones de asignación, y las horas solo cuando el ticket ya está cerrado (igual que en la pantalla).

- **Cómo funciona la huella (dos pasadas):** se genera el PDF sin huella y se calcula su SHA-256 (`hash_contenido`); ese valor se
  imprime al pie y el PDF se genera de nuevo. El SHA-256 de ese archivo final (`hash_sha256`) se guarda y es lo que se descarga o
  se adjunta, sin tocarlo después. Cada PDF deja una fila en `huellas_pdf_tickets`: ticket, ambos hashes, nombre, tamaño, fecha,
  quién lo generó, a quién se envió (`destinatario_tipo`, `destinatarios`) y el resultado (`estado_envio`).
- **Verificar un PDF:** en Windows `certutil -hashfile archivo.pdf SHA256` (o `Get-FileHash archivo.pdf`), y buscar ese valor:
  `SELECT * FROM huellas_pdf_tickets WHERE hash_sha256 = '…';`. Si no aparece, el archivo no es el que generó la intranet o fue
  modificado. La huella impresa al pie se busca en `hash_contenido`.
- **Correo:** sale de la misma cuenta de Soporte que el calendario (`php/_correo.php` y `php/correo_config.php`), con el PDF
  adjunto y la plantilla de tickets. Cada destinatario queda en `bitacora_correos_tickets` (tipo `historial_pdf`); si falla, el
  PDF y su huella quedan registrados igual y la pantalla dice a quién no le llegó.
- **Librería:** Dompdf 3 (Composer, `composer.json`), compatible con PHP 8.2/8.3. La carpeta `vendor/` **se sube al servidor** junto
  con el proyecto (o se ejecuta `composer install --no-dev` ahí). `vendor/.htaccess` impide abrirla desde el navegador. Necesita
  las extensiones `dom`, `mbstring` (activas en XAMPP y Hostinger). `diagnostico.php` avisa si falta la tabla o la librería.

**Bitácora de correos de tickets** (`bitacora_correos_tickets`): cada intento de envío de los tres avisos deja una fila con
el ticket, el destinatario, el tipo (`ticket_nuevo`, `asignacion`, `recordatorio`, `historial_pdf`), la fecha y hora, el estado (`exitoso` o
`fallido`) y el error si lo hubo. Se consulta en la intranet en **Administración → Bitácora de correos** (solo quien tiene el
módulo Administración; `php/tickets/bitacora_correos.php`), con filtros por estado, tipo, fechas y texto, y clic en el folio para
abrir el ticket. También desde phpMyAdmin: `SELECT * FROM bitacora_correos_tickets ORDER BY id_bitacora DESC;`.
Antes de enviar se busca ahí si ese mismo correo ya salió bien (columna `clave`), así nunca llega dos veces. Si un correo
falla, el ticket se crea, asigna o actualiza igual: el error queda en la bitácora y los recordatorios se reintentan solos.
Los tres avisos usan la misma plantilla HTML (`php/tickets/_plantilla_correo_ticket.php`) con su versión en texto plano.

**Comentarios permanentes** (`sql/021`): los comentarios de un ticket solo se pueden agregar. La base de datos rechaza
cualquier `UPDATE` o `DELETE` en `comentarios_ticket` (triggers `trg_comentarios_ticket_sin_editar` y
`trg_comentarios_ticket_sin_borrar`), venga de la intranet, de phpMyAdmin o de un script, y un ticket con comentarios ya no se
puede borrar. Así se conservan siempre el autor, el texto y la fecha. Si algún día hiciera falta corregir uno a mano, hay que
quitar el trigger con `DROP TRIGGER` y volver a ejecutar `sql/021` al terminar.

## Quién puede qué lo decide la base de datos

El código solo comprueba. Tablas que mandan:

| Tabla | Para qué |
|---|---|
| `roles` | Los roles. Se pueden crear nuevos sin tocar el código. |
| `modulos` | Módulos de la intranet. El código reconoce `Tickets`, `Administración` y `RH`. |
| `roles_modulos` | Qué módulos tiene cada rol. |
| `usuario_permisos` | Excepción por persona: `puede_ver = 1` concede un módulo; `puede_ver = 0` lo quita. |

Qué significa cada módulo:

- **Tickets**: atiende tickets (ve y trabaja los que le asignaron; aparece entre los asignables).
- **Administración**: ve todos los tickets, asigna, escala y cierra; gestiona usuarios; horas y reportes.
- **RH**: módulo de Recursos Humanos.
- Los **clientes** (tabla `clientes`) no tienen rol: siempre ven y crean sus propios tickets.

Los cambios se notan al recargar la intranet. Un empleado cuyo rol no tenga ningún módulo no puede iniciar sesión.

### Crear un rol nuevo (ejemplo)

```sql
INSERT INTO roles (nombre, descripcion) VALUES ('Supervisor', 'Supervisa tickets');

INSERT INTO roles_modulos (id_rol, id_modulo)
SELECT r.id_rol, m.id_modulo FROM roles r JOIN modulos m
WHERE r.nombre = 'Supervisor' AND m.nombre IN ('Tickets', 'Administración');
```

El rol nuevo aparece solo en Gestión de Usuarios. No hay que cambiar código.

### Excepción para una persona

Se hace en **Gestión de Usuarios**, al crear o editar a un empleado: en **Módulos de la intranet** (cada casilla lleva el nombre de
su menú: Administración, Gestión de Noticias, Gestión de Soporte, Contratos, Gestión de RH, Gestión Comercial) se marcan solos los
de su rol y se pueden agregar o quitar. En el menú lateral solo aparecen los menús que tiene: sin **Gestión de Soporte** (módulo
Tickets) tampoco ve Documentos ni Calendario. Los clientes no eligen módulos: ven sus tickets y, en Mis contratos, solo los suyos. En `usuario_permisos` queda solo la diferencia con el rol. La persona lo ve al recargar la página.
Al cambiarle el rol se vuelven a marcar los del rol nuevo. Nadie puede quitarse a sí mismo Administración, y siempre debe
quedar un administrador. También se puede hacer en la base:

```sql
-- darle RH a un empleado cuyo rol no lo tiene
INSERT INTO usuario_permisos (id_empleado, id_modulo, puede_ver)
SELECT 7, id_modulo, 1 FROM modulos WHERE nombre = 'RH'
ON DUPLICATE KEY UPDATE puede_ver = 1;
```

## Tickets

Tipos, prioridades, estados y países salen de los catálogos de la base (`cat_*`). El código usa por nombre los estados
`Abierto`, `Asignado`, `En proceso` y `Cerrado`. En pantalla, `Abierto` se ve como «En espera», `Asignado` y `En proceso` como
«En atención», y los estados finales (`es_final = 1`) como «Resuelto».

**Dos tipos de ticket** (`sql/026`). Quien crea el ticket debe elegir el tipo; según el tipo aparecen sus campos:

- **Técnico**: sistema afectado, ambiente (Producción o Pruebas), tipo de falla (lista), descripción del problema,
  mensaje de error (si aparece) y captura de pantalla (adjunto, si aplica).
- **Funcional**: sistema afectado, módulo afectado, funcionalidad involucrada, descripción del problema o solicitud,
  qué se esperaba obtener y captura de pantalla (adjunto, si aplica).

Todos son obligatorios menos el mensaje de error y la captura. Los valida también el servidor (`php/tickets/crear.php`).
Las listas de ambientes y tipos de falla están en `php/tickets/_tickets.php` (`AMBIENTES_TICKET`, `TIPOS_FALLA_TICKET`).
Los tipos anteriores (Incidencia, Solicitud, Consulta) quedaron desactivados y los tickets que los tenían pasaron al
tipo nuevo: Incidencia → Técnico; Solicitud y Consulta → Funcional. Así reportes y Excel siempre dicen Técnico o Funcional.

Los archivos adjuntos se guardan en `/storage/tickets` (tabla `adjuntos_ticket`). Se aceptan PDF, Word, Excel, CSV,
TXT, PowerPoint, imágenes PNG/JPG y ZIP, hasta 10 MB por archivo. Se pueden adjuntar al crear el ticket o después,
desde su detalle, mientras siga abierto.

## Notificaciones

Las crea el servidor (`php/_notificaciones.php`), no el navegador, así le llegan a la persona correcta en cualquier
computadora.

- **Administración recibe todo movimiento** de cualquier módulo (`avisarMovimiento()`): Tickets, RH, Comercial,
  Calendario, Usuarios y Reportes. En RH y Comercial sale de su función `bitacora()`, así que todo lo que se registra en
  la bitácora también avisa. Nunca le llega a quien hizo el cambio, ni repetido a quien ya recibió un aviso más específico.
- **Entrevistas de RH**: al programar, reprogramar, cancelar o cambiar de estado, avisa al equipo con el módulo RH.
- **Reuniones comerciales**: avisa al responsable y a quien la registró (también si se reasigna, reprograma o cancela).
- **Recordatorios de hoy y mañana** (`generarRecordatorios()`, al consultar la campana): reuniones del calendario,
  entrevistas de RH y reuniones comerciales. Cada uno se crea una sola vez gracias a la columna `clave`.
 La campana se actualiza cada minuto. Tabla `notificaciones_ticket`: `estado_envio = 'pendiente'` significa
sin leer, y `'enviado'` significa leída (`fecha_envio` = cuándo se leyó).

| Evento | Quién recibe el aviso |
|---|---|
| Ticket creado | El cliente (confirmación) y todos los de Administración |
| Ticket asignado o reasignado | El consultor nuevo, el anterior y el cliente |
| Comentario | Si comenta el cliente: el consultor (o Administración si no hay consultor). Si comenta el personal: el cliente y el consultor |
| Solución documentada | El cliente |
| Ticket cerrado | El cliente y el consultor |
| Reunión agendada | Los invitados nuevos. Si se cancela, todos los invitados |
| Documento subido | Administración y quienes atienden tickets |

Nadie recibe aviso de lo que hizo él mismo.

## Calendario de reuniones

Tablas `reuniones` y `reunion_participantes`. Las reuniones comerciales siguen en `reuniones_comerciales`. Administración
ve todas las reuniones; los demás ven las que crearon y aquellas a las que los invitaron. Solo quien creó la reunión, o
Administración, puede editarla. Las reuniones se agendan con al menos un día de anticipación.

## Contratos

Menú **Contratos** (`php/contratos/`, `js/controllers/ContratosController.js`). Usa las tablas que ya existían en la base
(`contratos`, `estados_contrato`, `documentos`, `firmas`, `historial_contratos`); los scripts son el de permisos (`sql/028`), el de Google Drive (`sql/030`)
y el de la firma de Innology (`sql/031`) y el de las firmas dentro del contrato (`sql/032`).

- **Quién:** solo los roles **Administrador** y **Jurídico** tienen el módulo **Contratos** (`sql/028_contratos_juridico.sql`;
  los demás roles no ven el menú y `php/contratos/` les responde 403). Ellos ven todos, crean, envían y cancelan. Cada **cliente** ve los suyos en **Mis contratos** (nunca los borradores) y los firma.
- **Submenús** (módulo Contratos): **Panel de contratos** (totales, seguimiento por estado, recientes, los que esperan firma
  y clientes recientes; todo es clicable), **Todos los contratos** (con filtros), **Clientes** (lista, detalle con sus contratos,
  nuevo, editar y activar/desactivar) y **Nuevo contrato**. Los clientes son los mismos de Gestión de Usuarios: se guardan con
  `php/usuarios/guardar.php` y `estado.php`, que con el módulo Contratos (sin Administración) solo dejan tocar clientes.
- **Flujo:** Borrador → Enviado → Visto (cuando el cliente lo abre) → Firmado por el cliente → Firmado (cuando firma Innology).
  Cualquiera menos Firmado se puede Cancelar
  (con motivo opcional). Todo movimiento queda en `historial_contratos`. Folio consecutivo por año: `CT-2026-0001`.
- **Nuevo contrato:** (también desde el detalle del cliente, ya con él elegido) cliente activo, título, descripción, fecha límite y el PDF (máx. 10 MB, se revisa que sea PDF de verdad).
  Queda en Borrador; el cliente lo ve hasta que se le envía.
- **Firma (dos partes):** primero el **cliente** y después **Innology Services**, que solo la puede hacer un **administrador**
  (módulo Contratos + módulo Administración; Jurídico no firma). Las dos se hacen en el detalle del contrato («Firmar contrato» /
  «Firmar por Innology»): se dibuja la firma (mouse o dedo) o se **sube una imagen de la firma** ya hecha (PNG o JPG; el navegador
  la acomoda en el recuadro y limpia el fondo, aunque sea una foto con sombra, y el historial anota «con una imagen de su firma»),
  se puede **borrar y volver a firmar** las veces que haga falta, y al
  **confirmar** ya no se puede cambiar (el servidor no acepta una segunda firma). Cada firma guarda la imagen
  (`firmas.firma_digital`), quién (`firmas.firmante` = cliente/innology, `id_cliente` o `id_empleado`), la fecha, la hora y la IP.
  Cada vez se genera una **copia del PDF con la hoja de firmas al final** (datos de cada firmante, su firma y la huella SHA-256 del
  PDF original); el original no se modifica. Tras la del cliente, la hoja dice que falta Innology; tras la de Innology, trae las
  dos. Si el PDF original cambió desde que se guardó, no se firma. Si el PDF usa un formato que la librería no puede leer, se
  genera solo la hoja como "Constancia" y la firma vale igual. Los contratos firmados antes de `sql/031` se quedan "Firmado".
- **Firmas dentro del contrato** (`sql/032`, tabla `contrato_ubicacion_firmas`): al **Enviar al cliente**, se abre el PDF
  (con pdf.js, en `js/vendor/pdfjs`) y la intranet busca sola dónde van la firma del cliente (texto «EL CLIENTE» /
  «EL CONTRATANTE»), la de Innology («EL PRESTADOR», «EL PROVEEDOR», «LA EMPRESA», «INNOLOGY…») y la fecha
  («el día ____ de ______ de 20__»). Quien envía revisa los recuadros, los mueve o cambia de tamaño con el mouse, dibuja los
  que falten y da **Guardar y enviar** (o **Enviar sin firmas en el contrato**). Mientras nadie firme se puede cambiar con
  «Revisar ubicación» en el detalle. Al firmar, cada firma se dibuja en su recuadro (recortada y con fondo transparente) y,
  cuando firman las dos partes, la fecha se escribe sobre las rayas. Las medidas se guardan en fracción de la página y van
  ligadas a la versión del PDF: si en Borrador se sube otra versión, se vuelven a ubicar. La hoja de firmas siempre va al final.
  Código: `js/contratos/UbicarFirmas.js`, `php/contratos/ubicacion.php` y `generarPdfFirmado()` en `_contratos.php`.
- **Avisos:** al enviar, campana y correo al cliente con el enlace `intranet.html#contrato=CT-…`. Cuando firma el cliente,
  campana y correo (con la copia firmada por él) a quienes tienen el módulo Contratos, y al cliente un aviso de que falta
  Innology. Cuando firma Innology, campana y correo al cliente y a ellos con el PDF firmado por ambas partes. Si el correo falla,
  el contrato sigue su curso. Salen de la cuenta general (`php/correo_config.php`) con la plantilla de los tickets.
- **Archivos:** Google Drive (ver abajo) o, si el entorno no lo tiene configurado, `/storage/contratos`. El navegador no los abre
  directo: `php/contratos/archivo.php` revisa el permiso.
  **Contratos del sistema anterior:** sus PDF estaban en `uploads/contratos/` del otro sitio. Para que se puedan abrir,
  copia esos archivos (con el mismo nombre) a `storage/contratos/`. Sus firmas se ven igual porque están en la base.
- **Librerías:** FPDI + FPDF y Google API Client (Composer, ya incluidas en `vendor/`). No necesitan la extensión GD.

### Documentos en Google Drive

Los archivos se guardan en el Drive de **una cuenta de la empresa**, en `Contratos Innology / Cliente / Año / archivo` (el año es
el del contrato). La base solo guarda los datos y los ID (`documentos`, `drive_carpetas`). Código: `php/contratos/_drive.php`
(conexión) y `_documentos.php` (guardar, leer, eliminar).

**1. Google Cloud** (https://console.cloud.google.com, con la cuenta de la empresa)

1. Crear un proyecto y, en *APIs y servicios > Biblioteca*, habilitar **Google Drive API**.
2. *Pantalla de consentimiento*: tipo **Interno** si la cuenta es de Google Workspace. Con una cuenta de Gmail normal es
   *Externo*, y hay que **publicar la aplicación**: en modo de prueba Google cancela la autorización cada 7 días.
   Permiso (scope): solo `.../auth/drive.file`.
3. *Credenciales > Crear > ID de cliente de OAuth*, tipo **Aplicación web**. URI de redirección autorizados:
   - Local: `http://localhost/intranet-innology/php/contratos/drive_callback.php`
   - Producción: `https://<dominio>/<carpeta, si hay>/php/contratos/drive_callback.php`

   Lo más seguro es un ID de cliente para local y otro para producción.

**2. Configuración de cada entorno.** Crear la carpeta `innology-privado` **fuera** de la pública y copiar ahí
`php/google_drive.example.php` con el nombre `google_drive.php`:

| Entorno | Ruta |
|---|---|
| XAMPP | `C:\xampp\innology-privado\google_drive.php` (junto a `htdocs`) |
| Hostinger | `domains/<dominio>/innology-privado/google_drive.php` (junto a `public_html`) |

| Valor | Qué es |
|---|---|
| `entorno` | `local` o `produccion`. Cada uno solo toca los archivos que él mismo subió |
| `client_id`, `client_secret` | Los del ID de cliente de OAuth |
| `redirect_uri` | Idéntica a la registrada en Google Cloud |
| `cuenta_empresa` | Única cuenta con la que se puede autorizar |
| `carpeta_principal` | Nombre de la carpeta principal. En local conviene otro, p. ej. `Contratos Innology (pruebas)` |
| `carpeta_principal_id` | Normalmente vacío. Solo sirve una carpeta creada por la intranet, no una hecha a mano |

La intranet encuentra la carpeta sola. Si tuviera que estar en otro lugar: `const RUTA_PRIVADA = '...';` en `php/conexion.php`.
PHP necesita permiso de escritura en ella: ahí guarda el token, cifrado (`google_drive_token.dat`), y lo renueva solo.

**3. Autorizar.** Como administrador: *Contratos > Panel de contratos > Almacenamiento de documentos > Autorizar cuenta*, entrar
con la cuenta de la empresa y aceptar. Después, **Probar conexión** sube, consulta, descarga y borra un archivo de prueba.

**Cómo se comporta**

- Sin configurar, los contratos se guardan en el hosting como antes. Configurado, Drive es obligatorio: si la subida falla, no se
  registra nada; si falla la base, el archivo se borra de Drive. `php php/cron/drive_huerfanos.php` muestra los que hubieran
  quedado sin registrar (con `--aplicar` van a la papelera).
- Al firmar, si Drive no entrega el PDF original no se firma; si solo falla subir la copia firmada, la firma vale y la copia se
  queda en el hosting hasta usar **Pasarlos a Drive** en el panel (también sube los anteriores; la copia del hosting se conserva).
- Si alguien cambia un archivo directamente en Drive, la intranet lo detecta por su huella SHA-256 y no lo entrega.
- **Eliminar** (solo el módulo Contratos): cualquier documento en Borrador o Cancelado; si ya se envió, solo los anexos; firmado,
  ninguno. Va a la papelera de Drive (30 días) y el registro queda como `Eliminado`.
- Los archivos son privados: nunca se crean enlaces, y si la carpeta se comparte con "cualquiera con el enlace" no se sube nada.

## Documentos

Tabla `documentos_intranet`; los archivos están en `/storage/documentos`. El personal ve todos los documentos del módulo
y los adjuntos de los tickets que puede ver. Un cliente ve solo lo que él subió y los adjuntos de sus tickets.

## Reportes mensuales

El Excel se arma en el navegador con los tickets de la base y la plantilla `Plantilla_Exportacion_Bitacora_Soporte.xlsx`.
Cada reporte generado queda en `reportes_generados`. El botón 📥 del historial vuelve a generar el reporte con los
datos actuales.

## Inicio

«Próximos eventos» muestra las reuniones y, a quien tiene RH, las entrevistas. «Cumpleaños» sale de Personal
(módulo RH). Ya no se guarda nada de esto en el navegador (`localStorage`).

## Personal de RH

Trainees, Jóvenes Construyendo el Futuro (JCF), internos y externos están en un solo apartado, **Personal**
(`php/rh/personal.php`, `js/rh/controllers/PersonalController.js`). Es solo el expediente de RH: **no** tiene relación
con la tabla `empleados` (las cuentas de la intranet).

- **Tablas** (`sql/022`): `cat_tipos_personal` (1 Trainee, 2 JCF, 3 Interno, 4 Externo), `personal` (datos generales:
  nombre, apellido paterno y materno por separado, teléfono, correo, nacimiento, dirección, observaciones, activo) y una
  tabla de detalle por tipo: `personal_trainee` (universidad, carrera, turno, estado de selección, fecha de inicio, horas
  requeridas, id del checador) y `personal_jcf` (experiencia, profesión, estado de selección, fecha de inicio, fecha de
  liberación, id del checador). La liberación del JCF (`fecha_fin`) no se captura: la base la calcula como **un año
  exacto** después de la fecha de inicio (`sql/024`), aunque la fecha de inicio se cambie desde phpMyAdmin.
  Internos y externos (`sql/025`): `personal_interno` y `personal_externo` (experiencia y puesto/profesión, obligatorio);
  una tabla por tipo para poder agregarles después sus propios campos.
- **Relacionadas**, todas con `id_personal`: `horas_personal`, `asistencia_personal`, `entrevistas_personal` y
  `documentos_personal`. Conservan el id que cada registro tenía antes.
- **Alta**: primero se elige el tipo; según el tipo aparecen sus campos. El tipo no se puede cambiar después.
- **Registros duplicados** (`php/_duplicados.php`, `js/avisoDuplicado.js`): al crear o editar se advierte en el formulario
  «Ya existe un registro con estos mismos datos: …» y se puede **Guardar de todos modos**. Personal: nombre completo,
  teléfono o correo (entre todos los tipos, activos o no). Empleados de Gestión de Usuarios: nombre completo o teléfono; el
  correo repetido no se puede forzar porque con él se inicia sesión. Cartera de clientes y alianzas: empresa o correo de
  contacto. No importan mayúsculas, acentos ni espacios; los teléfonos se comparan por sus últimos 10 números.
- **Nadie se borra**: cuando alguien termina se marca como **Inactivo** y su expediente se conserva.
- **Expediente** según el tipo: Trainee (estadía con avance de horas, fecha estimada de término y días restantes,
  entrevistas, registro de horas, documentos), JCF (programa con liberación y días restantes, entrevistas, asistencia,
  documentos), interno y externo (datos generales, datos laborales y documentos).
- **Proyección** (pestaña de Personal, `php/rh/proyeccion.php`): Trainees y JCF activos, sin los rechazados. Trainee:
  días hábiles completos (lunes a viernes) que necesita para sus horas restantes, según las horas al día de su turno
  (`horarios_turno.horas_dia`, `sql/029`: tiempo completo 9, matutino y vespertino 4). Ej.: 480 h ÷ 9 = 54 días. Sin horas
  registradas se cuenta desde su fecha de inicio; con horas, lo que falta se cuenta desde el día siguiente a su último
  registro (o desde hoy, si esa fecha ya pasó). No descuenta días festivos. Todo está en `terminoTrainee()`.
  JCF: no se cuentan horas; liberación (inicio + 1 año) y días restantes.
  Los días restantes y el semáforo se calculan igual en el expediente y en la proyección (`php/rh/_personal.php`). Semáforo:
  verde más de 30 días, amarillo 30 o menos, rojo 7 o menos o ya terminó. Arriba, cuántos terminan por mes.
- **Migración** (`sql/023`): copia todo sin tocar las tablas viejas (`trainees`, `pjcf`, `registro_horas_trainee`,
  `asistencia_jcf`, `agenda_entrevistas`, `documentos_cv`) y al final muestra una tabla «antes / migrados» que debe
  coincidir. Se puede ejecutar más de una vez sin duplicar. Los apellidos se separan por la primera palabra; los
  compuestos («De la Cruz») hay que corregirlos con «Editar datos». Las tablas viejas se borrarán con un script posterior (`sql/030` o siguiente) cuando
  se confirme que todo funciona.

## Noticias

- **En el Inicio** (`php/noticias/listar.php`, `detalle.php`): cada usuario ve solo las noticias **publicadas**,
  **vigentes** (fecha de publicación ya cumplida y, si tiene, "visible hasta" sin vencer) y dirigidas a él, de la más
  reciente a la más antigua. Borradores, programadas, vencidas y eliminadas no aparecen. Al abrir una se marca como
  leída (`noticia_lecturas`); las que no se han abierto llevan la etiqueta «Nueva».
- **Destinatarios**: *General* (todos, incluidos clientes) o *por módulo y/o rol* (se pueden elegir varios). Un
  empleado ve la noticia si tiene **alguno** de los módulos o roles elegidos; aunque coincida con varios, aparece una
  sola vez. Los clientes solo ven las generales. Módulos y roles son los de las tablas `modulos` y `roles`.
- **Gestión de Noticias** (menú Administración → `php/noticias/gestion.php`, `guardar.php`, `accion.php`): crear,
  editar, guardar borrador, publicar, pasar a borrador y eliminar (baja lógica). Solo quien tenga el módulo
  **Noticias**; `sql/008` se lo da a los roles con Administración. Para dárselo a otro rol o persona basta con
  `roles_modulos` / `usuario_permisos`, igual que los demás módulos.
- Imágenes .png/.jpg de hasta 5 MB en `storage/noticias/` (se sirven con `php/noticias/imagen.php`, que revisa
  permisos). Cada movimiento avisa a Administración por notificación.

## Comercial

Pantallas `view-com-*` dentro de `intranet.html` (menú «Comercial»). Solo las ven los empleados con el módulo
**Comercial** (`roles_modulos` / `usuario_permisos`); los clientes nunca. Quien además tiene **Administración** puede
editar, eliminar y administrar los catálogos; los demás agregan y consultan. Los responsables de las reuniones
comerciales son los empleados activos con el módulo Comercial.

- Servidor: `php/comercial/` (todas las peticiones pasan por `usuarioComercial()` en `_comun.php`, que usa la sesión
  de la intranet). Archivos en `/storage/comercial`.
- Navegador: `js/comercial/`; `main-comercial.js` exporta `iniciarComercial()` y `js/main.js` lo llama.
- Tablas: `cartera_clientes`, `cartera_alianzas`, `reuniones_comerciales`, `comentarios_comerciales`,
  `documentos_comerciales`, `plantillas_comerciales` y los catálogos `cat_*` (ya vienen en la base del equipo).
- El «Inicio comercial» de la página original no se usa en la intranet (se decidió quitarlo). Sus archivos
  (`InicioController.js`, `InicioView.js`, `php/comercial/inicio.php`) siguen en el proyecto, sin conectar.
