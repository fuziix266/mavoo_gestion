# Auditoría Técnica y Arquitectura — Mavoo Gestión (`gestion_laminas`)

> **Fecha:** 23 de diciembre de 2026  
> **Alcance:** Proyecto `gestion_laminas` (migración a Laminas MVC desde Laravel `mavoo_gestion`), esquema real de BD `bdgestion` (MariaDB 11 en producción / MySQL local) y carga inicial de jugadores FEPACHI.

---

## 1. Arquitectura General y Bases de Datos

| Componente | Tecnología | Base de Datos en Producción | Estado de Integración |
|---|---|---|---|
| **Mavoo Gestión (`gestion_laminas`)** | PHP 8 + Laminas MVC 3 | `bdgestion` (`socialmavoo-bdgestion`, MariaDB 11, puerto externo `3347`) | **Ente independiente**. Autentica contra `bdgestion.users` (bcrypt + Spatie roles/permisos). |
| **Mavoo Principal (`mavoo_laminas` / Flutter)** | Laminas + Flutter | `mavoo` (`socialmavoo-bdmavoo`, MySQL 8, puerto externo `3307`) | Separada; si se requieren datos cruzados se integrarán vía API. |

### Carga inicial de jugadores FEPACHI (`jugadores.xlsx`)
- Script idempotente creado en `gestion_laminas/bin/import_jugadores.php`.
- Respaldo previo en producción: `/tmp/backup_bdgestion_pre_jugadores.sql` (`161 KB`).
- **Resultados cargados y verificados en `bdgestion`:**
  - `users`: **1.925** (+1.896 nuevos, 1 reutilizado por RUT; correo `primernombre.primerapellido@mavoo.fit`, clave temporal bcrypt `temporal1234`).
  - `users_detalle`: **1.924** (RUT, género inferido, idioma `es-CL`).
  - `model_has_roles` (rol `jugador`, `id = 14`): **1.913**.
  - `mod_gestion_categorias_listas`: **42** (+37 categorías reales de pádel FEPACHI).
  - `user_categoria_lista`: **2.573** relaciones jugador ↔ categoría.
  - `jugador_membresias_fepachi`: **3.000** registros con puntos, `Federacion`, `UserId` externo y `MembershipId` único.

---

## 2. Esquema Real de Tablas Clave (`bdgestion`)

> Nota: El archivo antiguo `documentacion/modelo_bd.md` contenía tablas mezcladas de otras bases de datos locales. A continuación se documentan las tablas reales relevantes para `gestion_laminas`:

### Usuarios, Roles y Catálogos
- `users`: `id, uuid, pais_uuid, name, email (UNIQUE), email_verified_at, password, remember_token, created_at, updated_at`
- `users_detalle`: `id, uuid, user_id, nacimiento (DATE), genero (ENUM 'hombre','mujer'), idioma, documento, created_at, updated_at` *(Nota: `pais_uuid` ya NO existe aquí, fue movida a `users`)*
- `paises`: `id, uuid, pais, sigla, icono` *(Nota: NO existe columna `codigo`)*
- `roles`, `permissions`, `model_has_roles`, `model_has_permissions`, `role_has_permissions` (esquema Spatie, `model_type = 'App\\Models\\User'`)
- `deportes`: `id, uuid, deporte, alias (UNIQUE), activo`
- `deporte_accesos`: `id, uuid, deporte_uuid, nombre, descripcion, activo`
- `whatsapp`, `user_whatsapp`, `foto_perfil`
- `jugador_membresias_fepachi`: `id, user_id, external_user_id, membership_id (UNIQUE), categoria, categoria_lista_uuid, asociacion, federacion, puntos, estado`

### Módulo Ligas / Torneos
- `mod_eventos`: `id, uuid, inscripcion, titulo, user_id, marcas_activas, referencia_utc, deporte`
- `evento_user`: `id, mod_evento_id, user_id`
- `mod_gestion_ajustes`: `id, evento_id, deporte, nombre_evento, fecha_inicio, pais_uuid, direccion, correo_notificaciones, telefono, bloques_grupo, modalidad, pagina_web, inscripciones_inicio, inscripciones_cierre, restriccion_total, restriccion_diaria, descripcion_evento, valor_inscripcion, afiche_promocional, afiche_promocional_min, campos_bloqueados (JSON), referencia_utc` *(versionado: se inserta una fila nueva por cada guardado)*
- `mod_gestion_sedes_listas`: `id, uuid, user_id (NOT NULL), deporte, nombre, direccion`
- `mod_gestion_sedes`: `id, uuid, mod_evento_id, fecha_inicio, fecha_cierre, referencia_utc, activo`
- `mod_gestion_sedes_canchas`: `id, uuid (NOT NULL), sede_lista_uuid, mod_gestion_sede_id, cantidad, activo`
- `mod_gestion_sedes_restricciones`: `id, uuid (NOT NULL), mod_gestion_sede_id, hora_inicio, activo`
- `mod_gestion_categorias_listas`: `id, uuid, icono, titulo, subtitulo, deporte, orden`
- `mod_gestion_categorias_lista_acceso`: `user_id, categoria_lista_id` *(PK compuesta; NO tiene `id`, `mod_evento_id` ni `deporte`)*
- `mod_gestion_categorias`: `id, mod_evento_id, uuid, categoria (UUID de lista), color, inscritos, limite, a_considerar, estructura (VARCHAR 5), estructura_info (JSON), partidos (JSON), fixture (JSON), variables (JSON), activo` *(NO tiene columna `orden`)*
- `user_categoria_lista`: `id, user_id, categoria_lista_uuid`
- `mod_gestion_nominas`: `id, uuidB, uuid, rankingt_auto, rankingt_manual, orden, mod_gestion_categoria_uuid, usuarios_uuids (JSON si aplica), restricciones (JSON), referencia_utc` *(NO tiene `mod_categoria_id`)*
- `mod_gestion_nominas_detalles`: `id, uuid (NOT NULL), name (NOT NULL), ranking, pais_uuid, documento, numero, email (NOT NULL), restricciones, marcas, activo, mod_gestion_nomina_uuid, user_uuid, referencia_utc` *(NO tiene `nomina_uuid`, `user_id`, `rankingt_auto` ni `rankingt_manual`)*
- `mod_gestion_marcas`: `id, uuid, deporte, evento_id, user_id, marca (JSON), activo, formulario, obligatorio` *(NO existe tabla `mod_gestion_marcas_definicion`)*
- `mod_gestion_fixture`: `id, mod_evento_id, sede_id, bloqueos (JSON)` *(NO existe `mod_gestion_partidos_bloqueos`)*
- `mod_gestion_fixture_prog`: `id, mod_evento_id, fixture (JSON), duelos (JSON), parejas_programadas (JSON), logs (JSON)` *(NO existe `mod_gestion_partidos`)*
- `mod_gestion_rankings`: `id, uuid, url_token, urls_tokens, user_id, nombre_ranking, puntos_inscribirse, puntos_jugar_partido, puntos_fase_grupos, puntos_32avos, puntos_16avos, puntos_8vos, puntos_cuartos, puntos_semis, puntos_subcampeon, puntos_ganador, activo`
- `mod_ranking_evento_asociado`: `id, evento_id, ranking_uuid, categorias (JSON), porcentajes (JSON)`
- `mod_rankings`: `id, uuid, ranking_uuid, user_id, categoria_id, categoria_id_r, puntos, porc, evento_id, fase, resultado ('ganador'|'perdedor'), categoria_manual, puntos_manual`
- `mod_gestion_notificaciones`: `id, uuid, evento_id, user_id, estado ('pendiente'|'notificado'), plantilla, partidos (JSON NOT NULL)` *(NO existe `mod_gestion_notificaciones_plantilla`)*
- `mod_logs`: `id, uuid, id_evento, accion, detalle, privado, ip, seccion, user_id, user_agent`

### Módulo Reservas
- `reserva_sistemas`: `id, user_id, uuid, nombre_negocio, slug, precio_base, ...`
- `reserva_canchas`: `id, reserva_sistema_id, nombre, imagen, precio_especifico, amenities_ids, extras_ids` *(NO existen `tipo`, `cantidad`, `precio`, `descripcion`, `horario`)*
- `reservas`, `reserva_bloqueos`, `reserva_actividades`

---

## 3. Hallazgos de Auditoría (Errores Críticos y Altos)

### 3.1 Módulo `Ligas` (Gestión de Torneos)
| Severidad | Archivo | Problema |
|---|---|---|
| **CRÍTICO** | `module/Ligas/config/module.config.php` + `partials/menuh.phtml` | Las rutas base `/ligas/:deporte/<seccion>` no aceptan `[/:uuid]` opcional y `menuh.phtml` no propaga `uuid`; al cambiar de pestaña siempre se pierde el evento seleccionado. Faltan params de ruta en `actcat`, `reglas`, `ranking.edit`, `enviar-individual`. |
| **CRÍTICO** | `AjustesController.php` | `getPaises()` consulta columna inexistente `codigo` (es `sigla`); `guardarAction()` usa `dbQuery` para `UPDATE`, redirige mal a `ligas.ajustes` en vez de `ligas.ajustes.edit`, no convierte fechas/decimales vacíos a `null`, propiedad dinámica `$pdoSingleton` sin declarar. |
| **CRÍTICO** | `SedesController.php` | `indexAction()` deja `$sedes = []` sin consultar `mod_gestion_sedes`/canchas/restricciones; `agregarCancha` y `agregarRestricciones` omiten `uuid` (`NOT NULL`); `desactivarCancha` filtra por `sede_lista_uuid` en vez de `uuid`; `storeSedeLista` confunde `:uuid` del evento con la sede y omite `user_id` (`NOT NULL`). |
| **CRÍTICO** | `CategoriasController.php` | `indexAction()` ordena por `c.orden` inexistente (es `cl.orden`); `nuevacatAction()` inserta columna inexistente `orden` y `'grupos'` (6 chars) en `estructura VARCHAR(5)`; `agregarAcceso`/`eliminarAcceso` usan columnas inexistentes en `mod_gestion_categorias_lista_acceso`. |
| **CRÍTICO** | `NominasController.php` | Casi todas las queries usan columnas inexistentes (`nomina_uuid`, `mod_categoria_id`, `user_id`, `rankingt_auto/manual` en detalles, `users.telefono`, `users_detalle.pais_uuid`) y tabla inexistente `mod_gestion_marcas_definicion`. `editarAction()` llama a `inscribirAction()`. `moverAction()` escribe IDs en `orden` y busca `WHERE id = -1`. Respuestas JSON incompatibles con la vista (`ok` vs `success`). |
| **CRÍTICO** | `FixtureController.php` | 8 acciones CRUD apuntan a tablas inexistentes (`mod_gestion_partidos`, `mod_gestion_partidos_bloqueos`) en lugar de `mod_gestion_fixture` y `mod_gestion_fixture_prog`; `indexAction`/`categoriasAction` ordenan por `c.orden`; `linksAction` usa `s.sede_lista_uuid` inexistente; `fixture/index.phtml` usa rutas inválidas con `accion => ...`. |
| **CRÍTICO** | `RankingController.php` | Confunde `mod_rankings`, `mod_gestion_rankings` y `mod_ranking_evento_asociado` (inserta `nombre`/`puntos` JSON en `mod_rankings`, actualiza `aplicado` inexistente, `aplicarAction` intenta escribir en `mod_gestion_nominas_detalles`). |
| **ALTO** | `NotificacionesController.php` | Usa estado `'enviado'` en vez de `'notificado'`, consulta tabla inexistente `mod_gestion_notificaciones_plantilla` y omite columna `partidos NOT NULL`. |
| **ALTO** | `LogsController.php` + `logs/index.phtml` | No filtra por `id_evento`; la vista lee `$evento['logs']` en vez de `$this->logs` (siempre vacío). |
| **MEDIO** | `module/Ligas/Module.php` | Archivo duplicado con ruta rota (ya existe `module/Ligas/src/Module.php`). |

### 3.2 Módulo `Admin`
| Severidad | Archivo | Problema |
|---|---|---|
| **CRÍTICO** | `Admin/src/Controller/IndexController.php` | `dbQuery()` llama a `Connection::execute($sql, $params)` (solo acepta 1 argumento y devuelve `ResultInterface`, no `ResultSet`) → **todas** las consultas devuelven `[]`. `dbWrite()` llama al método inexistente `$this->dbLastInsertId()`. |
| **CRÍTICO** | `Admin/src/Controller/IndexController.php` | `updateUsuarioAction()` es un stub vacío; ausencia de control de autorización por rol (`dios`/`ceo`/`admin`). |
| **CRÍTICO** | `Admin/view/.../editar-modal.phtml` y `dios.phtml` | URLs construidas con `str_replace('.', '/', $baseCL)` producen 404 al enviar formularios. |
| **ALTO** | `Admin/src/Controller/IndexController.php` | `indexAction()` sin plantilla `admin/index/index.phtml` (500 en `/admin`); `diosUpdateAction()` pasa `""` a `DATE`/`ENUM`. |

### 3.3 Módulo `Reservas`
| Severidad | Archivo | Problema |
|---|---|---|
| **CRÍTICO** | `Reservas/src/Controller/IndexController.php` | `dbQuery()` roto + llamadas `->toArray()`/`->current()` sobre `array`; `->getConnection()->quote()` inexistente; `saveSistema()` declara `: ViewModel` pero retorna `Response` (`TypeError`); `reserva_canchas` usa 5 columnas inexistentes (`tipo, cantidad, precio, descripcion, horario`). |
| **ALTO** | `Reservas/src/Controller/IndexController.php` | `upsertSistemaConfig()` omite `slug`/`nombre_negocio` (`NOT NULL`); QR apunta a Google Charts (deprecado 404); falta filtro multi-tenant en dashboard. |

### 3.4 Módulo `Jugador`
| Severidad | Archivo | Problema |
|---|---|---|
| **CRÍTICO** | `Jugador/src/Controller/IndexController.php` | 7 acciones llaman a `->getConnection()->query()` sin `getResource()` → todas devuelven vacío/0 por el `catch`. |
| **ALTO** | `Jugador/src/Controller/IndexController.php` | `carreraAction()` tiene condición `WHERE` sin filtrar por `$userId` en el subselect y duplica eventos por historial de ajustes; `deporteAction()` no consulta rankings/membresías FEPACHI. |

### 3.5 Módulos `Application`, `Dashboard`, `Auth`, `Whatsapp`, `Mavoot`
- **`Application/view/layout/layout.phtml` (ALTO):** Nunca imprime `<?= $this->headScript() ?>` → `Chart.js` y `dayjs` en Dashboard fallan con `ReferenceError`. Loader global bloquea formularios AJAX con `preventDefault()`.
- **`Dashboard/src/Controller/DashboardController.php` (MEDIO):** `LEFT JOIN mod_gestion_ajustes` duplica eventos por historial; vista omite tarjeta de `futbol`; falta cast `(int)` en `$identity['id']`.
- **`Auth/src/Service/AuthService.php` y `AuthListener.php` (MEDIO):** Falta cast `(int)` en `$user['id']` para `strict_types=1`.
- **`Whatsapp` (ALTO):** `MetaWebhookController` (REST) no define `getList()`/`create()` → 405; `WapiWebhookController` omite `token NOT NULL` y falla en duplicados de `wa_id`; `WhatsappAuthService` no valida `expires_at`.
- **`Mavoot` (ALTO):** Endpoints públicos sin validación de `X-Mavoot-Worker-Key`; race condition en `claimMessage()` e `incrementBotResponses()`.

---

## 4. Datos Base Faltantes / A Limpiar en BD

1. **`deportes`:** Corregir nombre `"Boley"` → `"Vóleibol"` (`alias = 'voleibol'` o mantener alias) y activar deportes lógicos si se requieren (mantener `padel`, `tenis`, `futbol`, `pickleball` activos y añadir `voleibol` / `basquet` / `tenismesa` limpios).
2. **`deporte_accesos`:** Actualmente tiene **0 filas**. Poblar accesos base para los deportes activos (`Pádel`, `Tenis`, `Fútbol`, `Pickleball`).
3. **`mod_gestion_categorias_listas`:**
   - Reparar fila `id = 11` (`2ª Categoría`) que tiene `uuid = ''` (vacío).
   - Limpiar las 3 filas basura de pruebas (`TEST_CAT_E2E_*`).
   - Agregar categorías base para **`tenis`**, **`futbol`** y **`pickleball`** (actualmente solo existen categorías para `padel`), para que se puedan crear torneos completos en cualquier deporte.
4. **`mod_gestion_categorias_lista_acceso`:** Actualmente tiene **0 filas**. Asignar acceso a las categorías base a los usuarios organizadores (`admin`, `dios`, `ceo`) para que aparezcan disponibles al crear torneos.

---

## 5. Plan de Remediación y Verificación

1. **Datos base:** Crear script CLI idempotente `gestion_laminas/bin/seed_catalogos.php` para completar/limpiar `deportes`, `deporte_accesos`, `mod_gestion_categorias_listas` y `mod_gestion_categorias_lista_acceso` (aplicar primero en local y dejar listo para producción).
2. **Core (`Auth`, `Application`, `Dashboard`):** Corregir `layout.phtml` (`headScript()` y loader AJAX), cast `(int)` en `Auth`, deduplicación de ajustes y soporte `futbol` en `Dashboard`.
3. **Módulo `Ligas` (Flujo completo de torneos):** Corregir `module.config.php`, `menuh.phtml`, `IndexController`, `AjustesController`, `SedesController`, `CategoriasController`, `NominasController`, `FixtureController`, `RankingController`, `NotificacionesController`, `LogsController` y vistas asociadas. Eliminar duplicado `module/Ligas/Module.php`.
4. **Módulos `Admin`, `Reservas`, `Jugador`:** Corregir `dbQuery()`/`dbWrite()`, `updateUsuarioAction()`, rutas de vistas, `reserva_canchas`, `saveSistema()`, y todas las queries de `Jugador` (incluyendo soporte para mostrar categorías/puntos FEPACHI del jugador).
5. **Módulos `Whatsapp` y `Mavoot`:** Corregir dispatch de `MetaWebhookController`, `token`/upsert en `WapiWebhookController`, `expires_at` en `WhatsappAuthService`, y atomicidad/seguridad en `Mavoot`.
6. **Tests automatizados (PHPUnit):** Crear suite de pruebas integrales en `gestion_laminas/module/*/test/` verificando login, dashboard, ciclo completo de torneo (crear evento → ajustes → sedes/días/canchas/restricciones → categorías/estructura → nóminas/inscripción → fixture → ranking → notificaciones → logs), admin, reservas, jugador, whatsapp y mavoot.
