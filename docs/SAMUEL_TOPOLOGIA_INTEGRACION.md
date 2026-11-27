# Topología Técnica y Funcional de Samuel Empresarial — Guía de Integración con Consultora DH

> **Fecha de relevamiento:** 2026-11-27  
> **Origen analizado:** `http://64.79.71.234/Samuel/PrySamuelOperativo/index.html`  
> **Modo de análisis:** 100 % **solo lectura** (inspección de UI autenticada en vivo + lectura estática de vistas HTML y scripts `ControlVistas.js` / `FuncionesVistas.js` / `config.js`).  
> **Privacidad:** Cero datos personales (PII) de clientes reales registrados en este documento; cero mutaciones ejecutadas sobre Samuel Empresarial.

---

## 1. Resumen Ejecutivo

**Samuel Empresarial** es una plataforma operativa de gestión de seguridad social colombiana (PILA) orientada a empresas aliadas/agrupadoras de afiliaciones independientes y dependientes. Cubre el ciclo completo de negocio:

```mermaid
flowchart LR
    A["1. Parametrización\n(Aliado, Bancos, Terceros,\nConvenios, Tarifas)"] --> B["2. Afiliaciones\n(Pre-Afiliación, Afiliación,\nDctos PDF, ARL Sura/AXA)"]
    B --> C["3. Recaudo\n(Pagos Indiv./Masivos,\nCuentas de Cobro,\nConfirmación, Anulación)"]
    C --> D["4. Planillas PILA\n(Generar Planos .txt,\nARUS / SIMPLE,\nReportar y Pagar PSE)"]
    C --> E["5. Caja y Contabilidad\n(Cuadre Caja, Consolidado,\nIngresos y Gastos PUC)"]
    B --> F["6. Trámites y Servicios\n(Incapacidades CIE-10,\nSMS, Correos Masivos,\nInformes de Gestión)"]
```

### Inventario Global Relevado
- **11 módulos principales** + Dashboard principal (`main.html`) = **67 submenús** en `Public/Lib/menus.html`.
- **65 vistas operativas** verificadas (activas o en código estático).
- **1 pantalla rota (HTTP 404):** `ModuloTramites/Frm_Consulta_Carnet.html` (Carnetización).
- **1 pantalla con redirección SSO externa:** `ModuloInformes/RpInformeFacturacion.html` → `https://aportessimple-qa.blindem.com.co/sso/samuel?email=null&token=null`.
- **20 vistas críticas** auditadas a nivel de DOM + `<script>` inline para documentar todos sus campos, tipos, reglas de validación, endpoints exactos y payloads.

---

## 2. Arquitectura Técnica, Autenticación y Transporte

### 2.1 Stack Tecnológico
- **Frontend:** Aplicación SPA-híbrida basada en **jQuery + Bootstrap 4** (plantilla *Splite-Admin*), **DataTables** (`buttons`, `jszip`, `pdfmake`), **SweetAlert / SweetAlert2**, **iCheck**, **jquery.numeric**, **moment.js** y **Highcharts**.
- **Carga de vistas:** `Public/index.html` carga el menú `Public/Lib/menus.html` e inyecta fragmentos HTML dinámicamente en `.app-content` mediante `CargarPaginas(url, title)` desde `Public/Pages/<Modulo>/<Vista>.html`. Cada vista contiene su lógica en bloques `<script>` inline (no existen archivos `.js` dedicados por pantalla).
- **Asistente IA embebido:** `Public/js/config.js` (21.5 KB) y `Public/js/samuelsoporteia.js` (138 KB) contienen reglas operativas y diagnósticos de validación por formulario.
- **Backend PHP (REST-like):**
  - URL base (`UrlConexion`): `http://64.79.71.234/Samuel/`
  - **API Operativo (principal):** `ApiOperativo/public/index.php/<Controlador>/<Accion>`
  - **API Administrativo (catálogos/procesos compartidos):** `ApiAdministrativo/public/index.php/Adm_<Controlador>/<Accion>`
  - **Cierre de sesión:** `../../Control/Salir.php`

### 2.2 Autenticación, Sesión y Permisos
1. **Login (`index.html`):**
   - Formulario con `#usuario`, `#clave` y `#nom` (oculto).
   - Endpoint: `POST ApiOperativo/public/index.php/userLogin/LoginUsuario`.
2. **Estado de sesión en cliente (`sessionStorage`):**
   - Al autenticarse, guarda un JSON codificado en Base64 bajo `sessionStorage.getItem("objectKey")`.
   - Todas las vistas leen valores con `InformacionSecciones(clave, "login")` (`JSON.parse(atob(sessionStorage.getItem("objectKey")))[clave]`).
   - Claves críticas observadas en el código fuente:
     - `lose_aliada_id`: ID de la **Empresa Aliada** (tenant principal en casi todas las consultas y escrituras).
     - `lose_login_id`: ID del **usuario autenticado** (`lope_id_login` / `id_login` / `codigo`).
3. **Autorización de menús:**
   - `GET userLogin/ConsultarMenuPermisos_Operativo`
   - `GET userLogin/ConsultarUsuarioPermisos_Operativo?lope_id_login=<id>`
   - `GET userLogin/ConsultarAsesorLogueado?codigo=<lose_login_id>` (determina si el usuario tiene perfil de asesor restringido a sus propios afiliados/recibos).
4. **Mecanismo de envío de credenciales:**
   - **No existe header `Authorization: Bearer`**. El backend depende de las cookies de sesión PHP (`PHPSESSID`) y/o de los parámetros explícitos de empresa aliada y usuario en query/body.

### 2.3 Wrappers AJAX (`Public/js/ControlVistas.js`)

| Función JS | Método HTTP | Tipo de payload | Sincronía | Uso típico |
|---|---|---|---|---|
| `PresenteGet(parametros, url)` | `GET` | Query string (`Content-Type: application/json`) | `async: false` | Consultas de catálogos, búsquedas y algunas acciones |
| `PresentePost(parametros, url)` | `POST` | `application/x-www-form-urlencoded` (objeto o `serializeArray()`) | `async: false` | Escrituras estándar (Pagos, Terceros, Incapacidades, etc.) |
| `PresenteConDocumentos(parametros, url)` | `POST` | `multipart/form-data` (`FormData`) | `async: false` | Afiliaciones con PDF, carga de documentos, logos |
| `PresentePostPlanos(parametros, url)` | `POST` | Form-encoded | `async: false` | Transmisión/validación de planillas con modal de espera |
| `PresentePostAsycrono` / `PresenteGetAsycrono` | `POST` / `GET` | Form / Query | `async: true` | Cargas asíncronas puntuales |
| `PresenteGetAsycrono2(parametros, url)` | `GET` | Query string | `Promise` | Integraciones externas (`ApisExternasV1`: ARL Sura/AXA) |

- **Formato estándar de respuesta JSON:** `{ "response": true|false, "result": <array|object|id|string> }`.

### 2.4 Inconsistencias Críticas del API de Samuel (Muy Importante para el Conector)

> [!WARNING]
> El API de Samuel **no estandariza los nombres de los parámetros de tenant/usuario ni los verbos HTTP**. Un conector en Consultora DH debe encapsular cada endpoint en un método/DTO dedicado para evitar errores silenciosos.

| Inconsistencia | Variantes reales observadas en el código | Endpoints afectados |
|---|---|---|
| **ID de Empresa Aliada** | `aliada`, `id_aliada`, `id_aliado`, `afad_id_empresa_aliada`, `lose_aliada_id`, `idempresaaliada`, `id_empresa_aliada`, `emalad_aliado_id`, `logi_id_empresa_aliada`, **`alida`** *(typo real)* | `PlanoPlanillaEps_PA` usa **`alida`**; `GestionAfiliados` usa `afad_id_empresa_aliada`; `GestionPagos` usa `id_aliada`; `Bancos` usa `id_aliado`; `ApisExternasV1` usa `idempresaaliada` |
| **ID de Usuario** | `id_login`, `login`, `codigo`, `lope_id_login`, `inmo_login` | `GestionAfiliados`/`GestionPagos` usan `id_login`; `ConfirmacionReciboPagos` usa `login`; `ConsultarAsesorLogueado` usa `codigo` |
| **Tipo de documento** | Numérico `para_id` (`3`=CC, `143`=CE, `62`=PPT) vs. código corto de 2 letras (`CC`, `PA`, `RC`) | `IngresoAfiliado`/`PreAfiliacion`/`Terceros` usan `para_id`; `Usuarios.html` y `ModuloContribucionSolidaria/PreAfiliacion.html` usan código corto |
| **Mutación por `GET`** | Escritura de estado ejecutada con `PresenteGet` | `GET Afiliaciones/Activa_inactivarAfiliadosxIdentificacionxAliada` y `GET ApisExternasV1/Afiliaciones*Arl` |
| **Sin HTTPS (HTTP plano)** | `http://64.79.71.234/Samuel/...` | Todo el tráfico viaja sin TLS; exige precauciones estrictas de red/credenciales |

---

## 3. Mapa Completo de Módulos y Pantallas (11 Módulos, 67 Submenús)

### Dashboard (`Public/Pages/main.html`)
- **KPIs:** Total Afiliados (`ConsultarCantidadAfiliadosXAliada`), Ingresos (`ConsultarCantidadIngresosXAliada`), Retiros (`ConsultarCantidadRetirosXAliada`), Recibos Con/Sin Admin (`ConsultarCantidadRecibosConSinXAdmin`).
- **Herramientas rápidas:** Consulta BDUA/RUAF (`Tipo de Identificación`, `Identificación` → botones `CONSULTAR`, `AFILIAR`), tabla `LISTADO DE PREAFILIADOS`, `CONSULTAR CODIGOS EMPRESAS` (credenciales EPS por empresa), videos tutoriales y enlaces normativos (Planilla K MinSalud).

### Módulo 1: Parametrización (9 pantallas)
| # | Menú | Ruta (`Public/Pages/...`) | Función principal | Notas |
|---|---|---|---|---|
| 1 | Configuración | `ModuloParametrizacion/Configuracion.html` | Datos empresa aliada, tarifas fijas de afiliación/admin, reglas de recibo, logo, correo SMTP | Clave para reglas de confirmación y formato de recibo |
| 2 | Terceros | `ModuloParametrizacion/Terceros.html` | CRUD de Asesores (`52`) y Empresas Cliente (`53`) | 26 campos + tabla `#tercero_tabla` |
| 3 | Bancos | `ModuloParametrizacion/Bancos.html` | Cuentas bancarias de la empresa aliada (AHORRO/CORRIENTE) | Usadas en Caja, Pagos y Planillas |
| 4 | Convenios | `ModuloParametrizacion/Comisiones.html` | Reglas de comisión por tercero y riesgo ARL 1–5 (`P` porcentaje / `V` valor) | Prefijo `aftc_*` |
| 5 | Inactivar Afiliados | `ModulosAfiliaciones/FrmInactivarAfiliado.html` | Consulta afiliado, revisa histórico afiliaciones/pagos e inactiva con observación | Llama `GET Activa_inactivarAfiliadosxIdentificacionxAliada` |
| 6 | Parámetros Adicionales | `ModuloParametrizacion/FrmParametrosAdicionales.html` | Valores/recargos adicionales para EPS, CCF, AFP y ARL 1–5 | Prefijo `emalad_*` |
| 7 | Cambiar Administración | `ModuloParametrizacion/FrmCambioAdministracion.html` | Actualización masiva de tarifas de administración (`valornuevo[]`) | Incluye modal de ayuda |
| 8 | Asiento Contable | `ModulosIngresosGastos/FrmMovimientos.html` | Asientos multi-línea `INGRESOS`/`GASTOS`, tercero, concepto PUC, medio de pago y banco | Tabla `#gastos_tabla` |
| 9 | P. P. | `ModuloPlanillas/GenerarPlanillaCompleta2.html` | Generador especializado `PLANILLA INTEGRAL` (`opciongenera=32`) | Selector de tipo/subtipo inline por fila |

### Módulo 2: Afiliaciones (6 pantallas)
| # | Menú | Ruta (`Public/Pages/...`) | Función principal | Notas |
|---|---|---|---|---|
| 1 | Pre-Afiliación | `ModulosAfiliaciones/PreAfiliacion.html` | Registro preliminar + cálculo y generación de recibo inicial | 30 campos |
| 2 | Afiliación | `ModulosAfiliaciones/IngresoAfiliado.html` | Alta/edición completa del afiliado, subsistemas, IBC, servicios adicionales, beneficiarios y PDF cédula | 52 inputs; consulta BDUA/RUAF y Subtipo |
| 3 | Cargar Dctos Afiliado | `ModulosAfiliaciones/FrmDocumentosAfiliacion.html` | Carga/consulta de 5 soportes PDF (`CC`, `EPS`, `ARL`, `CCF`, `AFP`) | Multipart `FormData` |
| 4 | Listado Afiliados | `ModulosAfiliaciones/ListadoAfiliados.html` | Listado exportable (39 columnas) filtrable por Empresa Planilla, Cliente, Asesor y Estado (`54/55/56`) | DataTables Excel/PDF |
| 5 | Consulta Afiliado | `ModulosAfiliaciones/ConsultaTodoAfiliado.html` | Vista 360° con 4 tablas (afiliaciones, documentos, recibos, planillas) y accesos directos a editar/inactivar/pagar/incapacidad | Centraliza todo el historial del afiliado |
| 6 | Generar ARL | `ModulosAfiliaciones/FrmGenerarArl.html` | Afiliación automática ante ARL (AXA `166`, SURA `173`) y descarga de certificado (`166`/`174`) | Requiere paso posterior a la afiliación |

### Módulo 3: Contribución Solidaria (4 pantallas — oculto por rol en el menú actual)
| # | Menú | Ruta (`Public/Pages/...`) | Función principal | Notas |
|---|---|---|---|---|
| 1 | Reclasificación | `ModuloContribucionSolidaria/PreAfiliacion.html` | Solicitud de reclasificación + beneficiarios + `afda_pdf` | Usa códigos cortos de tipo doc |
| 2 | Afiliación | `ModuloContribucionSolidaria/IngresoContribucion.html` | Afiliación con `afad_id_plan=1000` y `afad_clasificacionsisben` (D1–D21) | Régimen especial Sisbén |
| 3 | Generar Planillas CS | `ModuloPlanillas/GenerarPlanilla_D.html` | Generación de planilla Contribución Solidaria (`opciongenera=1`) | Variante dedicada |
| 4 | Listado Afiliados | `ModuloContribucionSolidaria/ListadoAfiliados.html` | Listado con columna `Grupo Sisben` | Exportable |

### Módulo 4: Recaudo (10 pantallas)
| # | Menú | Ruta (`Public/Pages/...`) | Función principal | Notas |
|---|---|---|---|---|
| 1 | Pagos | `ModuloPagos/Pagos.html` | Liquidación individual (`LIQUIDAR`) y generación de recibo (`GENERAR`), días parciales, novedad Retiro, otros conceptos | `tiporecibo = "IN"` |
| 2 | Pagos Masivos | `ModuloPagos/FrmPagosMasivos.html` | Recaudo masivo por Cliente, Asesor o Empresa Planilla y Periodo | `GestionPagosMasivosV2` |
| 3 | Confirmación Recibo Pago | `ModuloPagos/ConfirmacionReciboPago.html` | Confirmación de recibos diarios antes de permitir planilla | Obligatorio si está activo en Configuración |
| 4 | Retiros Masivos | `ModuloPagos/FrmRetirosMasivo.html` | Generación masiva de recibos de retiro (`periodo`, `dias`, `admon`) | Tabla `#beneficiario_tabla` |
| 5 | Anulación Pagos | `ModuloPagos/AnulacionPagos.html` | Anulación individual de recibos con motivo (`tipo=20`) | Bloquea anulación de retiro si el afiliado fue recreado |
| 6 | Anulación Masiva Pagos | `ModuloPagos/AnulacionMasivaPagos.html` | Anulación en lote (máximo 30 recibos por consulta) | Botón `Anular todo` |
| 7 | Impresión Pagos | `ModuloPagos/ImpresionPagos.html` | Búsqueda y reimpresión de recibos (tabla de 35 columnas) | Incluye filtro por fechas |
| 8 | Cuenta x Cobro | `ModuloPagos/CuentasCobro.html` | Emisión de cuentas de cobro individuales o por cliente/asesor + otros conceptos | `GestionCuentaCobroOperativo` |
| 9 | Imp. Cuentas x Cobro | `ModuloPagos/ImpresionCxc.html` | Consulta e impresión de cuentas de cobro por rango de fechas | `ConsultarCuentasCobroFecha` |
| 10 | Impresión x Afiliado | `ModuloPagos/ImpresionPagosXafiliado.html` | Historial e impresión de recibos por identificación del afiliado | `#recibos_tabla` |

### Módulo 5: Ingresos y Gastos (4 pantallas)
| # | Menú | Ruta (`Public/Pages/...`) | Función principal |
|---|---|---|---|
| 1 | Cuentas | `ModulosIngresosGastos/Frmcuentas.html` | Plan de cuentas PUC (`cuco_cuentapuc`, `cuco_descripcion`, `cuco_naturaleza`: INGRESOS/GASTOS) |
| 2 | Ingresos - Gastos | `ModulosIngresosGastos/Frmgastos.html` | Registro de comprobantes de ingreso o egreso en efectivo/banco (`enca_*`, `deta_*`) |
| 3 | Anulación De Ingresos y Gastos | `ModulosIngresosGastos/FrmAnulacionIngresosGastos.html` | Anulación de comprobantes contables por número o fecha |
| 4 | Listados De Ingresos y Gastos | `ModulosIngresosGastos/FrmListadoIngresosGastos.html` | Informe por rango de fechas y tipo (`1=Ingresos`, `2=Gastos`) |

### Módulo 6: Planillas (6 pantallas)
| # | Menú | Ruta (`Public/Pages/...`) | Función principal | Notas |
|---|---|---|---|---|
| 1 | Generar Planillas | `ModuloPlanillas/GenerarPlanillaCompleta1.html` | Constructor principal de archivos planos PILA `.txt` + validación ARUS/SIMPLE + registro de pago | 12 opciones de generación y 10 modales de confirmación |
| 2 | Generar Planillas Emp. Exp | `ModuloPlanillas/GenerarPlanillaCompletaExp.html` | Planillas para empresas expulsadas de ARL (`AYC EXP=1`, `PAGOS AUTO EXP=31`, `PLAN 5 EXP=25`) | Flujo especial |
| 3 | Reportar Planilla | `ModuloPlanillas/ConsultarPlanilla2025.html` | Transmisión/reporte de planillas generadas en estado `P` | `TrasmitirUpdtPlanillasPlan2025` |
| 4 | Pagar Planilla | `ModuloPlanillas/ConsultarPagarPlanilla2025.html` | Pago de planillas en estado `A` (flujo PSE / transferencia + validación ARUS/SIMPLE) | Guarda `idtranferencia` |
| 5 | Consultar Planilla | `ModuloPlanillas/ConsultarPlanilla.html` | Histórico por periodo/fechas/empresa (`Planilla_N`, `Vr_Planilla_N`, `Fecha Planilla_N`) | Auditoría |
| 6 | Eliminar Planilla | `ModuloPlanillas/Frm_EliminarPlanilla.html` | Eliminación de líneas/planilla por `plpa_nombre_archivo_planilla` | Requiere anular recibo asociado primero |

### Módulo 7: Servicios (4 pantallas)
| # | Menú | Ruta (`Public/Pages/...`) | Función principal | Notas |
|---|---|---|---|---|
| 1 | Envío Directo SMS | `ModuloServicios/CampanaEnvioSms.html` | Campañas SMS (máx. 145 caracteres) filtradas por estado, recaudo, periodo y tercero | Clic en sidebar redirige a Home; vista estática accesible |
| 2 | Correos Masivos | `ModuloServicios/CorreoMasivo.html` | Envío masivo vía SMTP + carga `.zip` (`file_zip[]`, máx. 20 MB) emparejado a afiliados del periodo | Usa `EliminarFicherosDeUnaCarpeta` |
| 3 | Listado Consumo SMS | `ModuloServicios/InformeAliadosConSms.html` | Reporte de consumo SMS por rango de fechas | `#planilla-tabla` |
| 4 | Comprar Paquete SMS | `ModuloServicios/CompraPaqueteSms.html` | Compra de paquetes SMS (1.000–10.000) e histórico `#paquete` | `paq_*` / `come_*` |

### Módulo 8: Caja (8 pantallas)
| # | Menú | Ruta (`Public/Pages/...`) | Función principal | Notas |
|---|---|---|---|---|
| 1 | Cuadre De Caja | `ModuloCaja/CuadreCajaSede.html` | Cierre diario por sede (`usuario`, `fecha`, `efectivo`, `banco`) | |
| 2 | Cuadre De Caja X Usuario | `ModuloCaja/CuadreCajaSedeXUsuario.html` | Cierre de caja individual por operador | |
| 3 | Informe Cuadre De Caja | `ModuloInformes/InformeCuadreCaja.html` | Informe de diferencias de cuadre de caja (`#Cuadre`) | |
| 4 | Informe Cuadre De Caja X Usuario | `ModuloInformes/InformeCuadreCajaXUsuario.html` | Diferencias de cuadre por usuario | |
| 5 | Consolidado de Caja | `ModuloCaja/ConsolidadoCaja.html` | Consolidación detallada en 3 tablas (`#consolidado_tabla` 43 cols, totales, otros conceptos) | Reporte financiero más completo |
| 6 | Informe De Recibos | `ModuloCaja/InformeRecibos.html` | Auditoría y diferencias de recibos (`#recibos_tabla`) | |
| 7 | Informe De Facturación Aliado | `ModuloInformes/RpInformeFacturacion.html` | Redirige a portal externo Blindem QA (`aportessimple-qa.blindem.com.co/sso/samuel`) | Bloqueado/externo |
| 8 | Anular Cuadre de Caja | `ModuloCaja/AnulaCuadreCaja.html` | Anulación de cierres de caja por `fecha` | Oculto por permisos |

### Módulo 9: Trámites (5 pantallas)
| # | Menú | Ruta (`Public/Pages/...`) | Función principal | Notas |
|---|---|---|---|---|
| 1 | Incapacidad | `ModuloTramites/Frm_Incapacidades.html` | Radicación de incapacidades/licencias (`inen_*`), código CIE-10, prórroga y soporte PDF | 2 pasos: guardar registro + subir archivo |
| 2 | Info. Incapacidad | `ModuloTramites/ListadosIncapacidades.html` | Seguimiento de incapacidades (`Dar Seguimiento`, `PDF`, `Genera Recibo`) | |
| 3 | Actualizar Estados | `ModuloTramites/ListadosIncapacidad_estado.html` | Cambio de estado (`172..177`) y registro de pago/consignación al afiliado | `ActualizacionCambioEstado` |
| 4 | Anular Incapacidad | `ModuloTramites/Frm_AnularIncapacidades.html` | Anulación de incapacidad con motivo | |
| 5 | Carnetización | `ModuloTramites/Frm_Consulta_Carnet.html` | **HTTP 404 Not Found** | Vista inexistente en servidor |

### Módulo 10: Informes (8 pantallas)
| # | Menú | Ruta (`Public/Pages/...`) | Función principal |
|---|---|---|---|
| 1 | Informe Afiliados | `ModuloInformes/RpInformeEspecialAfiliados.html` | Informe especial de afiliados (23 columnas, permite ver/modificar) |
| 2 | Listado Pagos | `ModuloPagos/ListadoPagos.html` | Informe de recibos de pago por rango de fechas (20 columnas) |
| 3 | Listado De Confirmación | `ModuloInformes/ListadoConfirmacionReciboPago.html` | Auditoría de recibos confirmados |
| 4 | Afiliados Sin Recaudo | `ModuloInformes/ListadoAfiliadosPendientePago.html` | Morosos / pendientes de pago para un `periodo` |
| 5 | Afiliados Con Planillas | `ModuloInformes/ListadoAfiliadoPlanillaPaga.html` | Cruce entre recaudo y planilla pagada (`Diferencia (Admin)`) |
| 6 | Informe Incapacidad Detallado | `ModuloInformes/ListadoIncapacidades_detallado.html` | Reporte completo de incapacidades, seguimiento y desembolsos (29 cols) |
| 7 | Informe De Retiros x Periodo | `ModuloInformes/InformeRetiroPeriodo.html` | Retiros por rango de fechas |
| 8 | Informe De Planilla Paga | `ModuloInformes/InformeAfiliadoPlanillaPaga.html` | Búsqueda de afiliados por `plpa_nombre_archivo_planilla` o `afda_numeroidentificacion` |

### Módulo 11: Perfiles (3 pantallas)
| # | Menú | Ruta (`Public/Pages/...`) | Función principal |
|---|---|---|---|
| 1 | Usuarios | `ModuloUsuarios/Usuarios.html` | Gestión de usuarios del aliado (`logi_*`, estado `A`/`I`, tipo `TS`/`SS`/`VS`/`LS`) |
| 2 | Permisos | `ModuloUsuarios/Perfiles.html` | Asignación granular de más de 60 checkboxes `menu[]` por `lope_id_login` |
| 3 | Cambio Clave | `ModuloUsuarios/FrmCambioClave.html` | Cambio de contraseña (`clave`, `clave1`) |

---

## 4. Esquemas Exactos de Campos, Tipos de Datos y Endpoints por Módulo Clave

### 4.1 Afiliación Completa (`ModulosAfiliaciones/IngresoAfiliado.html`)

**Endpoints principales:**
- `GET Afiliaciones/ConsultarAfiliadosxIdentificacionxAliada` — `{ identificacion, id_aliada }` (verifica existencia activa)
- `GET Afiliaciones/ConsultarAfiliadosxIdentificacionPreAfiliacion` — `{ identificacion }` (precarga desde pre-afiliación)
- `GET Afiliaciones/ConsultarAfiliadosxIdentificacionxAliadaRetirado` — `{ identificacion, id_aliada }` (verifica reingreso)
- `GET Afiliaciones/ConsultarAfiliadosDatosId` — carga detalle completo para edición (`op` de modificación)
- `GET ApisExternas/ConsultaBDUARUAF` — consulta EPS/AFP oficial externa por documento
- `GET ApisExternas/ConsultaSubtipo` — valida subtipo de cotizante PILA
- `GET Afiliaciones/CalcularAfiliacion` — `{ ibc, plan, aliada, porcearl, tercerocliente }`
- `GET Afiliaciones/ConsultarAutoCompleteCargo` y `GET Parametrizacion/ConsultarCargosRiesgoEmpresa`
- `POST Afiliaciones/GestionAfiliados` (**multipart `FormData`**) — crea o actualiza afiliado; añade `afad_arl`, `afad_id_empresa_aliada`, `id_login`, `idservicio_inactivo[]`. Retorna `{ response: true, result: <id> }`.
- `POST Afiliaciones/subirPdf` — carga individual de PDF si se ejecuta separado.

**Campos requeridos y opcionales:**

| Campo (`id`/`name`) | Tipo | Req. | Valores / Formato / Propósito |
|---|---|---|---|
| `afad_id_plan` | `select` (int) | Sí | Plan comercial del aliado (`Parametrizacion/ConsultarPlanes`: ej. `74, 75, 78, 79, 80, 81`) |
| `afad_id_empresa_planilla` | `select` (int) | Sí | Empresa empleadora/agrupadora donde cotiza (`ConsultarEmpresaPlanillaAliada`) |
| `afad_id_empresa_cliente` | `select` (int) | No | Tercero tipo `53` (Empresa Cliente) |
| `afad_id_asesor` | `select` (int) | No | Tercero tipo `52` (Asesor comercial) |
| `afda_id_tipo_identificacion` | `select` (int) | Sí | Catálogo Dominio `2` (`3`=CC, `143`=CE, `62`=PPT, etc.) |
| `afda_numeroidentificacion` | `string` (dígitos) | Sí | Solo números, sin puntos ni guiones |
| `afda_primerapellido` | `string` | Sí | Solo letras y espacios |
| `afda_segundoapellido` | `string` | No | Solo letras y espacios |
| `afda_primernombre` | `string` | Sí | Solo letras y espacios |
| `afda_segundonombre` | `string` | No | Solo letras y espacios |
| `afda_id_departamento` | `select` (code) | Sí | `Generales/ConsultaPaisDepartamento` (`pade_codigo`) |
| `afda_id_ciudad` | `select` (code) | Sí | `Generales/ConsultaPaisCiudadDepartamento?codigo=<dept>` (`paci_codigo`) |
| `afda_direccion` | `string` | Sí | **Prohibido `#` y `-`** (ej. `Calle 45 No 12 23`) |
| `afda_barrio` | `string` | No | Barrio de residencia |
| `afda_id_sexo` | `select` (int) | Sí | Dominio `3` (`14`=F, `15`=M, `16`=Ambos, `17`=Indefinido) |
| `afda_telefono` | `tel` (dígitos) | No | Teléfono fijo (solo dígitos) |
| `afda_celular` | `tel` (dígitos) | Sí | Celular principal (solo dígitos) |
| `afda_email` | `email` | No | Formato correo válido sin espacios |
| `afad_fechainicioafiliacion` | `date` (`YYYY-MM-DD`) | Sí | Fecha de ingreso (dispara `ValidaFecha`) |
| `afda_fechaexpedicion` | `date` (`YYYY-MM-DD`) | Sí | Fecha de expedición del documento |
| `afda_fechanacimiento` | `date` (`YYYY-MM-DD`) | Sí | Fecha de nacimiento |
| `afad_eps` / `afad_id_eps` | `select` | Sí | Flag SI/NO (`46`/`47`) + ID administradora EPS (`ConsultaTipoServicioDetalle`) |
| `riesgo_arl` / `afad_riesgo_arl` | `select` | Sí | Aseguradora ARL (derivada de Empresa Planilla, `disabled`) + Nivel de riesgo (`0`..`5`, Dominio `28`) |
| `afad_ccf` / `afad_id_ccf` | `select` | Sí | Flag Con Caja + ID Caja de Compensación |
| `afad_afp` / `afad_id_pension` | `select` | Sí | Flag Pensión SI/NO + ID Fondo de Pensión |
| `afad_id_tipo_cotizante` | `select` (code) | Sí | Código PILA Dominio `16` (`01`..`34`) |
| `afad_id_subtipo_cotizante` | `select` (code) | Sí | Código PILA Dominio `18` (`00`, `01`..`12`, `99`, etc.) |
| `afda_cargo` / `afda_idcargo` | `string` / `hidden` | No | Cargo laboral / código de riesgo |
| `file_pdf` | `file` (PDF) | No | Documento de identidad escaneado |
| `afad_id_ibc` | `number` | Sí | Ingreso Base de Cotización (default actual observado: `1750905`) |
| `afad_valor_administracion` | `number`/`string` | Sí | Valor de administración mensual (COP) |
| `afda_tipoperiodo` | `select` (int) | No | Dominio `19` (`100`=VIGENTE, `101`=VENCIDO) |
| `servicioadi` / `valormes` | repetible | No | Servicios adicionales mensuales (`#servicio-tabla`) |
| `afda_contacto_nombre/telefono/celular` | `string` | No | Contacto de emergencia |
| `tipoid/id/nombre/parentezco_beneficiario1..N` | repetible | No | Beneficiarios (`#beneficiario-tabla`, parentesco Dominio `13`) |
| `afda_observacion` | `string` | No | Máximo **200 caracteres** |
| `op`, `afda_id`, `afda_consecutivo_afiliacion` | `hidden` | Interno | Control operación (crear vs. actualizar) e IDs |

### 4.2 Pre-Afiliación (`PreAfiliacion.html`), Documentos, Inactivación y ARL

- **Pre-Afiliación (`POST Afiliaciones/GestionPreAfiliados`):**
  - Mismos datos básicos de `IngresoAfiliado` (sin departamento/ciudad/expedición/nacimiento/subtipo/PDF) + `afad_valor_afiliacion` (req), `afad_id_forma_pago` (Dominio `15`, req), `afad_descripcion_forma_pago` (No. comprobante), inyectando `afad_arl`, `afad_id_empresa_aliada`, `id_login`.
- **Cargar Documentos (`POST Afiliaciones/subirDocumentos` — multipart `FormData`):**
  - Consulta previa: `GET Afiliaciones/ConsultarDocumentosAfiliacion` (`{ identificacion, id_aliada }`).
  - Carga: `afda_id`, `identificacion`, `lose_aliada_id`, y archivos opcionales `file_cc`, `file_eps`, `file_arl`, `file_ccf`, `file_afp` (o `archivo`).
- **Inactivar Afiliado (`GET Afiliaciones/Activa_inactivarAfiliadosxIdentificacionxAliada`):**
  - Parámetros: `{ afda_id, id_aliada, id_login, afda_observacion, afda_numeroidentificacion }`. *(¡Atención: usa verbo `GET`!)*
- **Generar ARL y Certificado (`FrmGenerarArl.html`):**
  - Consulta previa: `GET Afiliaciones/ConsultarUsuariosAfiliacionArl` (`{ identificacion, id_aliada }`) → devuelve `afda_id`, `emus_id_arl`, `fecha_naci`.
  - Afiliación automática según `emus_id_arl`:
    - `166` (AXA Colpatria): `GET ApisExternasV1/AfiliacionesAxaArl?numeroidentificacion=<doc>&idempresaaliada=<aliada>`
    - `173` (SURA): `GET ApisExternasV1/AfiliacionesSuraArl?numeroidentificacion=<doc>&idempresaaliada=<aliada>`
  - Certificado ARL:
    - `166` o `174` (La Equidad): `GET ApisExternasV1/CertificadoAxaArl?numeroidentificacion=<doc>&idempresaaliada=<aliada>`
    - `173` (SURA): abre portal público `https://www.sura.co/arl/afiliacion/consulta`.

### 4.3 Recaudo y Pagos (`Pagos.html`, `FrmPagosMasivos.html`, `ConfirmacionReciboPago.html`, `AnulacionPagos.html`, `CuentasCobro.html`)

| Operación | Endpoint exacto | Verbo | Parámetros / Payload clave |
|---|---|---|---|
| Buscar pendiente de pago (indiv.) | `Recaudos/ConsultarAfiliadoSinPagoPeriodo` | `GET` | `{ id_afiliado, tipoid_afiliado, aliada, periodo_div }` |
| Buscar pendientes (masivo) | `Recaudos/ConsultarAfiliadoClienteSinPagoPeriodo` / `...Asesor...` / `...EmpresaPlanilla` | `GET` | `{ id_cliente|id_asesor, aliada, periodo_div, empresaplanilla }` |
| Liquidar cotización | `Afiliaciones/CalcularValorPago` | `GET` | `{ plan, aliada, ibc, admon, dias, fechaingreso, id, periodo, riesgo, planespecial }` |
| Consultar servicios adic. | `Afiliaciones/ConsultarAfiliadosxIdafiliadoxServicios` | `GET` | `{ idafiliado }` |
| **Generar recibo individual** | `Recaudos/GestionPagos` | `POST` | Campos `#Formulario` (`identificacion`, `id_afiliadoDato`, `periodo`, desglose `v_arl[0]`, `v_eps[0]`, `v_ccf[0]`, `v_pension[0]`, `v_fsfsp[0]`, `v_parafiscales[0]`, `valor_fsfsp`, `valor_parafiscales`, `valor_vacaciones`, `total_cta`, otros conceptos, `recaudo`, `fecha_pago`, `afad_id_forma_pago`, `referencia_pago_1`, `referencia_pago_2`, `afad_descripcion_forma_pago`, `afda_observacion`) + `id_aliada`, `id_login`, `tiporecibo: "IN"` |
| **Generar pagos masivos** | `Recaudos/GestionPagosMasivosV2` | `POST` | Selección múltiple por cliente/asesor/empresa + mismos campos de recaudo y medio de pago |
| **Confirmar recibo** | `Recaudos/ConfirmacionReciboPagos` | `POST` | `recibo`, `rpded_observacion_confirmacion`, `aliada`, `login` |
| **Anular recibo** | `Recaudos/AnulacionReciboPagos` | `POST` | `id_sesion`, `id_recibo`, `numero_recibo`, `motivo_anulacion` (`ConsultarMotivoAnulacion?tipo=20`), `motivo_observacion`, `op`, `peticion`. Respuestas: `'TRUE'`, `'ACTIVO'` (retiro bloqueado por reingreso) o error |
| **Generar cuenta de cobro** | `CuentaCobro/GestionCuentaCobroOperativo` | `POST` | Consulta previa con `ConsultarAfiliadoAsesorSinPagoPeriodo2` (`tipoConsulta: 'A'|'C'`) o `ConsultarAfiliadoSinPagoPeriodo` + liquidación y otros conceptos |

### 4.4 Planillas PILA (`GenerarPlanillaCompleta1.html`, `ConsultarPlanilla2025.html`, `ConsultarPagarPlanilla2025.html`, `Frm_EliminarPlanilla.html`)

- **Consulta de afiliados con recaudo listo para planilla:**
  - `GET Recaudos/ConsultarAfiliadoConPagoPeriodoOpciones` → `{ empresaplanilla, aliada, periodo, novedad: 'N', opcion }`
- **Valores exactos de `opciongenera`:**
  - `1`: OPCION A Y C | `32`: PLANILLA INTEGRAL (EPS - ARL - CCF) | `25`: PLAN 5 | `26`: PLANILLA (Opción Nueva) | `33`: PLANILLA PLAN 10 | `22`: PLANILLA CCF Y ARL | `8`: ASOINTEGRAL | `5`: TIPO K (ARL riesgo 1–3) | `6`: TIPO Y (ARL riesgo 4–5) | `7`: TIPO J (mora) | `PPSN`: PRUEBAS
- **Generación de archivos planos PILA (`POST`):**
  - `PlanoPlanilla/PlanoPlanillaEps`, `PlanoPlanillaEps_A`, `PlanoPlanillaEps_C`, `PlanoPlanillaEps_PA`, `PlanoPlanillaEps_X`
  - Payload en `PlanoPlanillaEps_PA`: `#Formulario` + **`alida`** *(typo real del backend)* + `nombreplano` + `tipoplanilla` (`'E'`).
- **Validación ante operadores PILA (`POST`):**
  - `ApisExternasV1/ValidarPlanillaARUS`
  - `ApisExternasV1/ValidarPlanillaSimpleEmpresa`
  - Reciben/devuelven: `{ idplanilla, numeroplanilla, nit, totales, pse }`.
- **Registro de pago, reporte y eliminación:**
  - `POST PlanoPlanilla/GestionPagosPlanilla` / `GestionPagosPlanillaNovedad` / `GestionPagosPlanillaTranferenicaFinal` (`{ idplanilla, idtranferencia }`)
  - `POST ApiAdministrativo/public/index.php/Adm_Procesos/ActualizarPlanillaPago` (`forma_pago*`, `banco_origen*`, `valorplanilla*`, `valorpagado*`, `operador*`, `numeroplanilla*`, `numeroplanillaarl*`)
  - `GET InformesGestion/ConsultarPlanillasPlan2025` (`{ id_aliada, estadoplanilla: 'P'|'A' }`) y `POST InformesGestion/TrasmitirUpdtPlanillasPlan2025` (reporte)
  - `GET Adm_Procesos/ConsultarAfiliadoConPlanilla` + `POST Adm_Procesos/EliminarPlanilla` (`{ plpa_nombre_archivo_planilla, aliada }`)

### 4.5 Parametrización (`Terceros.html`, `Bancos.html`, `Configuracion.html`)

- **Terceros (`POST Terceros/GestionTerceros`):**
  - Consulta: `GET Terceros/ConsultarTerceroXEmpresaliada?id=<aliada>` y `GET Terceros/ConsultarTerceroxIdentificacion?identificacion=<doc>&id_aliada=<aliada>`.
  - Campos obligatorios: `afte_id_tipo_identificacion` (Dom. 2), `afte_numeroidentificacion`, `afte_estado_tercero` (Dom. 1), `afte_primerapellido`, `afte_primernombre`, `afte_id_sexo` (Dom. 3), `afte_codigo_departamento`, `afte_codigo_ciudad`, `afte_barrio`, `afte_direccion` (sin `#` ni `-`), `afte_telefono`, `afte_celular`, `afte_email`, `afte_id_tipo_tercero` (`52`=ASESOR, `53`=EMPRESA CLIENTE), `afte_pago_mensual` (Dom. 9), `afte_imprime_precio_real` (Dom. 9). Opcionales: segundos nombres/apellidos, contactos 1 y 2 (`nombre/telefono/celular/email`). Inyecta `afad_id_empresa_aliada` e `id_login`.
- **Bancos (`POST Bancos/GestionBancos`):**
  - Consulta: `GET Bancos/ConsultarBancosXEmpresaliada?id_aliado=<aliada>` y `GET Bancos/ConsultarBancosxId?id=<id>&id_aliada=<aliada>`.
  - Campos obligatorios: `ban_nombre`, `banc_tipo` (`AHORRO`|`CORRIENTE`), `banc_cuenta`, `banc_estado` (Dom. 1).
- **Configuración Aliado (`POST Parametrizacion/ActualizaEmpresaAliadaParametros` + `POST Parametrizacion/SubirArchivo`):**
  - Consulta: `GET Aliados/ConsultarAliadosId?id=<aliada>` y `GET Aliados/ConsultarAliadoParametrizacion?aliada=<aliada>`.
  - Parámetros clave de comportamiento del tenant: `eapa_valor_afiliacion_fijo`, `eapa_valor_administracion`, `emal_valor_ccf_100`, `email_confirmacion_pago` *(controla si Recaudo requiere confirmación previa a Planilla)*, `email_cobro_parcial_admon` (`SI`/`NO`), `eapa_imprime_recibo_pago` (`S`/`N`), `eapa_presentacion_recibo_pago` (`A` Sin Valores / `D` Con Valores), `emal_imprime_periodo` (`C` Cotización / `S` Servicio), `emal_impresion_pos` (`N` Media Carta / `S` POS), `eapa_prefijo_recibo_pago` (`RC`), `eapa_inicio_recibo_pago`, `emal_correo_*` (SMTP) y `file_logo` (`archivo` + `id_empresa_aliada`).

### 4.6 Trámites — Incapacidades (`Frm_Incapacidades.html`, `ListadosIncapacidad_estado.html`)

- **Validaciones previas (`GET`):**
  - `Afiliaciones/Consultar_AfiliadoDatos_Identificacion_Aliada_estados_all` (`{ identificacion, id_aliada }`)
  - `Tramites/ValidarIncapacidadxIdentificacionxAliada` (`{ id_aliada, id_afiliado, fecha_expedicion }`)
  - `Tramites/ValidarIncapacidadxfecha_inicial_final` (`{ id_aliada, id_afiliado, fecha_inicial, fecha_final }`)
  - `Tramites/ConsultarAutoCompleteDiagnostico` / `ConsultarAutoCompleteDiagnosticoxcodigo` (catálogo CIE-10)
- **Radicación en 2 pasos (`POST`):**
  1. `POST Tramites/GestionIncapacidad`: `inen_fecha_inicio`, `inen_fecha_final`, `inen_fecha_expedicion`, `inen_dias` (calculado), `inen_id_incapacidad_tipo` (Dom. 6: `29` Común, `30` Maternidad, `31` Paternidad), `inen_incapacidad_prorroga` (Dom. 9: SI/NO), `inen_codigo_diagnostico` (CIE-10), `inen_nombre_diagnostico`, `inen_causa` (Dom. 24), `inen_incapacidad_observacion`, más ocultos `afad_id_empresa_aliada`, `afad_id_empresa_planilla`, `id_login`, `afda_id_afiliado`, `afda_id_tipo_identificacion`, `afda_numeroidentificacion`, `afad_id_eps_inc`, `afad_arl_inc`. Devuelve `result = <id_incapacidad>`.
  2. Si hay archivo (`inen_archivo`): `POST Tramites/CargarDocumentoIncapacidad` (`FormData`).
- **Actualización de estado (`POST Tramites/ActualizacionCambioEstado`):**
  - Consulta: `GET Tramites/ConsultarIncapacidadxEstadoxAliada` / `ConsultarIncapacidadxIdentificacionxAliada_estado` / `ConsultarMovimientosIncapacidadxAfiliado`.
  - Campos modal: `id_inca_encabezado`, `inmo_login`, `inca_estado` (Dom. 25: `172`..`177`), `inca_nota`, `inca_fecha_estado`.

### 4.7 Endpoints de Catálogos Compartidos (`Public/js/FuncionesVistas.js`)

| Endpoint (`GET`) | Claves retornadas | Propósito |
|---|---|---|
| `Generales/ConsultaDominoReferencia?id=<N>` | `para_id`, `para_referencianombre`, `para_referencianombrecorto` | Catálogos maestros (ver §5) |
| `Generales/ConsultaPaisDepartamento` | `pade_codigo`, `pade_nombre` | Departamentos de Colombia |
| `Generales/ConsultaPaisCiudadDepartamento?codigo=<dept>` | `paci_codigo`, `paci_nombre` | Municipios por departamento |
| `Generales/ConsultaTipoServicioDetalle?id=<1..4>` | `sede_id`, `sede_nombre`, `sede_nombrecorto` | EPS / ARL / CCF / AFP y servicios |
| `ApiAdministrativo/.../Adm_Administradora/Consultar_Empresa_Administradora` | `emad_id`, `emad_razonsocial` | Administradoras de seguridad social |
| `Recaudos/ConsultarPeriodos` | `fechas`, `fechas_servicio` | Periodos de cotización y servicio |
| `Parametrizacion/ConsultarPlanes` | `plan_id`, `plan_nombre` | Planes comerciales |
| `Parametrizacion/ConsultarEmpresaPlanillaAliada` | `emus_id`, `emus_nombre` | Empresas planilla asignadas al aliado |
| `Parametrizacion/ConsultarEmpresaUsuaria` / `...Plan` | `emus_id`, `emus_nombre`, `emus_nit` | Empresas usuarias / planilla |
| `Parametrizacion/ConsultarMotivoAnulacion?tipo=20` | `para_id`, `para_referencianombre` | Motivos de anulación de recibos |
| `Terceros/ConsultarTercerosTipos?tipo=<52\|53>&aliada=<id>` | `afte_id`, `afte_primer*`, `afte_segundo*` | Asesores (`52`) y Empresas Cliente (`53`) |
| `Bancos/ConsultarBancosXEmpresaliada?id_aliado=<id>` | `id`, `ban_nombre` | Bancos activos del aliado |
| `Generales/ConsultarOtrosConceptos` | `codo_id`, `codo_nombre` | Conceptos adicionales de recaudo |
| `Generales/ConsultaConcepto` | `cuco_id`, `cuco_descripcion` | Cuentas PUC de ingresos/gastos |
| `Generales/ConsultarUsuarios?aliada=<id>` | `logi_id`, `logi_nombrecompleto` | Usuarios del aliado |
| `Generales/ConsultaTipoUsuario?id=27` | `TS`, `SS`, `VS`, `LS` | Roles operativos |

---

## 5. Diccionario de Prefijos de Entidad y Catálogos de Dominio

### 5.1 Convención de Prefijos de Columnas
- `emal_*` / `eapa_*` / `emalad_*`: Empresa Aliada y su parametrización.
- `emus_*` / `euss_*` / `emde_*` / `emca_*`: Empresa Usuaria / Planilla, sucursales, departamentos y cargos.
- `afte_*` / `aftc_*`: Terceros (Asesores / Empresas Cliente) y Convenios de comisión.
- `afda_*` / `afad_*`: Afiliado — datos personales (`afda_*`) y afiliación/subsistemas (`afad_*`).
- `cuco_*` / `enca_*` / `deta_*`: Plan de cuentas PUC, encabezado y detalle de ingresos/gastos.
- `inen_*` / `inmo_*`: Encabezado y movimientos de Incapacidades.
- `plpa_*`: Planillas pagadas/generadas.
- `logi_*` / `lope_*`: Usuarios y permisos de menú.
- `come_*` / `paq_*`: Paquetes y consumos SMS.

### 5.2 Catálogos Verificados (`Generales/ConsultaDominoReferencia?id=<N>`)

| Dominio ID | Concepto | Valores exactos (`para_id` → significado) |
|---|---|---|
| `1` | Estado general | Activo / Inactivo (usado en Terceros, Bancos, etc.) |
| `2` | Tipo de identificación | `3` CC · `4` Pasaporte · `5` RC · `6` TI · `7` IFE · `8` Pasaporte Diplomático · `9` NIT · `10` Registro Pendiente · `11` NUI · `12` NUIP · `13` PEP · `62` PPT · `143` CE · `187` Salvoconducto · `7093` PC (PEP-TUTOR) |
| `3` | Sexo | `14` FEMENINO · `15` MASCULINO · `16` AMBOS · `17` INDEFINIDO |
| `6` | Tipo de incapacidad | `29` Enfermedad Común · `30` Licencia Maternidad · `31` Licencia Paternidad |
| `9` | SI/NO y Aseguradoras ARL | `46` SI · `47` NO \| ARL: `166` AXA Colpatria · `167` Seguros Bolívar · `168` Aurora · `169` Alfa · `170` Liberty · `171` Positiva · `172` Colmena · `173` Sura · `174` La Equidad · `175` Mapfre · `235` Sin ARL · `238` Colsanitas |
| `11` | Tipo de tercero | `52` ASESOR · `53` EMPRESA CLIENTE |
| `12` | Estado de afiliación | `54` PREAFILIADO · `55` AFILIADO · `56` RETIRADO |
| `13` | Parentesco beneficiario | `68` Padre · `69` Madre · `70` Hermano(a) · `71` Tío · `72` Hijo · `78` Cónyuge |
| `15` | Medios de pago | `66` Efectivo · `67` Banco · `73` Cruce · `74` Baloto · `146` Datáfono · `148` Retiro Sin Pago · `179` Gane · `183` Transferencia · `184` Nequi · `185` Daviplata · `186` Mixto · `188` Cartera · `238` Anticipo · `7089` Llave Bre-B · `7090` Corresponsal · `7091` Cajero · `7092` Interbancario |
| `16` | Tipo cotizante PILA | Códigos oficiales PILA (`01` Dependiente, `02` Doméstico, `03` Independiente, ..., `34`) |
| `18` | Subtipo cotizante PILA | `00` No pensionado · `01`–`12` · `99` Sin pago de pensión · `NA`, `TA`, `EC`, `TE`, `ER` |
| `19` | Tipo periodo de cobro | `100` VIGENTE (mes actual) · `101` VENCIDO (mes vencido / dependiente SAS) |
| `24` | Causa externa (Incap.) | `157`–`171` (Accidente de trabajo, Tránsito, Enfermedad general, Laboral, etc.) |
| `25` | Estado de incapacidad | `172` Radicado · `173` Aprobado · `174` Rechazado · `175` Con Tutela · `176` Consignado Banco · `177` Pagada Afiliado |
| `28` | Clase de riesgo ARL | `0` (0.000%) · `1` (0.522%) · `2` (1.044%) · `3` (2.436%) · `4` (4.350%) · `5` (6.960%) |
| `27` (TipoUsuario) | Roles de usuario | `TS` Asesor Comercial · `SS` Usuario Sucursal · `VS` Verificador · `LS` Líder Sucursal |

---

## 6. Reglas de Validación Estrictas y Dependencias de Negocio

1. **Direcciones (`afda_direccion`, `afte_direccion`, `emal_direccion`):** El backend rechaza `#` y `-`. Normalizar antes de enviar (ej. `Calle 45 #12-23` → `Calle 45 No 12 23`).
2. **Nombres y apellidos:** Solo letras y espacios (sin dígitos ni signos).
3. **Documentos y teléfonos:** Solo dígitos (sin puntos, espacios ni guiones).
4. **Observaciones (`afda_observacion`):** Máximo **200 caracteres** en Afiliación, Pre-Afiliación y Pagos.
5. **Coherencia Pensión ↔ Subtipo PILA:**
   - Si `AFP = SI` → `afad_id_subtipo_cotizante = '00'`.
   - Si `AFP = NO` → `afad_id_subtipo_cotizante = '99'` (o `03`/`04` para pensionados/extranjeros sin CC).
   - Para liquidar CCF sin EPS, Samuel exige guardar temporalmente `EPS = SI` y luego `EPS = NO` antes de liquidar días de CCF en Recaudo.
6. **Cadena obligatoria de estados:**
   - `Afiliación (55)` → `Recaudo (Recibo)` → `Confirmación Recibo` *(si `email_confirmacion_pago` está activo)* → `Generar Planilla` → `Validar/Pagar/Reportar Planilla`.
7. **Restricciones de reversión:**
   - No se puede anular un recibo de **Retiro** si el afiliado ya fue creado nuevamente en la misma empresa aliada (respuesta `'ACTIVO'`).
   - No se puede eliminar una **Planilla** vinculada a recibos sin anular/desvincular primero el recibo en `AnulacionPagos`.

---

## 7. Matriz de Mapeo e Integración: Consultora DH ↔ Samuel Empresarial

### 7.1 Correspondencia de Entidades y Brechas de Datos (Gaps)

| Consultora DH (Modelo Laravel) | Samuel Empresarial | Estado de Mapeo | Brechas / Transformaciones Necesarias |
|---|---|---|---|
| `Client` (`document_type`, `document_number`, `first_names`, `last_names`, `email`, `phone`, `address`, `city`, `department`, `status`) | Afiliado (`afda_*` + `afad_*`) | **Parcial (70 %)** | 1) Dividir `first_names`/`last_names` en 1er/2do nombre y 1er/2do apellido.<br>2) Mapear `DocumentType` (`CC`→`3`, `CE`→`143`, `TI`→`6`, `PPT`→`62`, `PASSPORT`→`4`).<br>3) Sanitizar `address` (quitar `#` y `-`).<br>4) **Campos faltantes en `Client`:** `fecha_nacimiento`, `fecha_expedicion`, `sexo`, `barrio`, `telefono_fijo`, `contacto_emergencia`, `beneficiarios`, `tipo_cotizante`, `subtipo_cotizante`, `ibc`, `tipo_periodo_cobro`, `plan_id_samuel`. |
| `Company` (`legal_name`, `trade_name`, `tax_id`, `verification_digit`, contacto) | `Empresa Planilla` (`emus_*`) o `Tercero Cliente` (`afte_*`, tipo `53`) | **Parcial (80 %)** | Distinguir claramente si una `Company` en Consultora DH actúa como **Empresa Planilla** (`emus_id`) o como **Empresa Cliente** (`afte_id` tipo `53`) mediante tabla de mapeo. |
| `ClientCompanyAssignment` (`started_on`, `ended_on`, `job_title`) | `afad_id_empresa_planilla`, `afad_fechainicioafiliacion`, `afda_cargo` | **Alto (85 %)** | `ended_on` corresponde a novedad de **Retiro** en Recaudo o **Inactivación** (`Activa_inactivarAfiliadosxIdentificacionxAliada`). |
| `ClientAffiliation` + `SocialSecurityEntity` (`type`: EPS/AFP/ARL/CCF, `arl_risk_class` 1..5, `code`) | `afad_eps`/`afad_id_eps`, `afad_afp`/`afad_id_pension`, `afad_ccf`/`afad_id_ccf`, `riesgo_arl`/`afad_riesgo_arl` | **Alto (85 %)** | Mapear `social_security_entities.id` ↔ IDs `sede_id`/`emad_id`/ARL (`166`..`238`) de Samuel en una tabla de correspondencia. |
| `ClientDocument` (`document_type_id`, `stored_path`, `mime_type`) | `FrmDocumentosAfiliacion` (`file_cc`, `file_eps`, `file_arl`, `file_ccf`, `file_afp`) | **Directo (95 %)** | Mapear `DocumentType` local a los 5 slots fijos de Samuel y subir vía `POST Afiliaciones/subirDocumentos` (`FormData`). |
| `Payment` (`amount_cop`, `received_on`, `method`, `reference`, `voided_at`, `void_reason`) | `Recaudos/GestionPagos`, `ConfirmacionReciboPagos`, `AnulacionReciboPagos` | **Parcial (75 %)** | 1) `PaymentMethod` local tiene 4 valores (`cash`→`66`, `bank_transfer`→`183`, `deposit`→`67`, `other`→configurable) vs. 18 IDs en Samuel (Nequi `184`, Daviplata `185`, Bre-B `7089`, etc.).<br>2) Antes de `GestionPagos`, siempre invocar `CalcularValorPago` para obtener el desglose exacto (`v_arl`, `v_eps`, `v_ccf`, `v_pension`, `admon`). |
| `ContributionSheet` + `ContributionSheetLine` (`operator`: SIMPLE/ARUS, `sheet_number`, `status`, `paid_on`) | `ModuloPlanillas` (`GenerarPlanillaCompleta1`, `ValidarPlanillaARUS`, `ValidarPlanillaSimpleEmpresa`, `ConsultarPlanilla`) | **Alto (85 %)** | Consultora DH ya modela `PlanillaOperator::Simple` y `PlanillaOperator::Arus`, coincidiendo exactamente con los 2 endpoints externos de Samuel. Guardar `plpa_nombre_archivo_planilla` y `idplanilla`. |
| `ClientNovelty` (`category`, `title`, `details`, `occurred_on`) | `ModuloTramites` (`Incapacidades`: `inen_*`) | **Parcial (50 %)** | Si se integran incapacidades, extender/crear entidad con `fecha_inicio`, `fecha_final`, `fecha_expedicion`, `tipo_incapacidad` (`29/30/31`), `prorroga`, `codigo_cie10`, `causa_externa` (`157..171`) y archivo soporte. |

### 7.2 Arquitectura Recomendada para la Integración en Consultora DH

1. **Almacenamiento seguro de credenciales (`IntegrationSetting`):**
   - Guardar `base_url`, `username`, `password` (cifrado con `Crypt::encryptString`) y `aliada_id` esperado en `IntegrationSetting` (igual que Telegram/AI), nunca hardcodeado en `.env` ni en código fuente.
2. **Capa cliente dedicada (`App\Services\Samuel\SamuelClient`):**
   - Usa `Illuminate\Support\Facades\Http` con `CookieJar` persistente en Redis (TTL controlado) y re-login automático ante sesión expirada.
   - Expone métodos tipados por dominio (`SamuelCatalogService`, `SamuelAffiliationService`, `SamuelPaymentService`, `SamuelPlanillaService`, `SamuelDisabilityService`) que ocultan las inconsistencias de nombres (`aliada` vs `id_aliada` vs `alida` vs `afad_id_empresa_aliada`) y los verbos peculiares (`GET` de inactivación).
   - Incluye un **Sanitizador de Payloads** obligatorio (remueve `#` y `-` de direcciones, limpia puntos/espacios de cédulas y teléfonos, trunca observaciones a 200 caracteres y valida coherencia `AFP ↔ subtipo_cotizante`).
3. **Tablas puente e idempotencia (`samuel_entity_mappings` y `samuel_sync_logs`):**
   - Mapear `(local_type, local_id) ↔ (samuel_entity, samuel_id, samuel_code, last_synced_at)` para clientes (`afda_id`), empresas (`emus_id`/`afte_id`), entidades SS (`sede_id`/`emad_id`), recibos (`id_recibo`) y planillas (`idplanilla`).
   - Registrar cada llamada con correlación, latencia, código HTTP y respuesta resumida (sin PII sensible en logs planos) para auditoría e idempotencia (evitar duplicar recibos o afiliaciones ante reintentos).
4. **Gobernanza y Seguridad (Reglas `AGENTS.md`):**
   - **Lecturas y sincronización de catálogos/consultas** (BDUA/RUAF, consulta 360° de afiliado, pendientes de pago, estado de planillas, certificados ARL): pueden ejecutarse automáticamente o bajo demanda con caché Redis.
   - **Escrituras en Samuel** (afiliar, inactivar, generar recibo, confirmar/anular pago, generar/pagar/eliminar planilla, radicar incapacidad): deben pasar siempre por **flujo de previsualización + confirmación humana idempotente** (Regla 7), con validación previa contra `CalcularAfiliacion` / `CalcularValorPago` y registro en `AuditEvent`.
   - **Riesgo de transporte HTTP plano:** Dado que `64.79.71.234` opera sobre HTTP sin TLS, restringir las peticiones salientes únicamente desde el backend Laravel (nunca desde el navegador del usuario), idealmente sobre túnel/VPN si el proveedor de Samuel lo habilita a futuro.

### 7.3 Hoja de Ruta Sugerida por Fases
- **Fase 1 (Solo lectura — bajo riesgo, alto valor inmediato):** Conector autenticado + sincronización de catálogos (`Dominios`, `Departamentos/Ciudades`, `Planes`, `Empresas Planilla`, `EPS/ARL/CCF/AFP`, `Terceros`) + consultas en vivo desde Consultora DH (BDUA/RUAF, Consulta 360° de afiliado, Afiliados sin recaudo, Histórico de recibos y planillas).
- **Fase 2 (Afiliaciones y Documentos):** Enriquecer ficha de `Client` con campos faltantes de Samuel + flujo asistido "Enviar a Samuel" (`PreAfiliacion` / `GestionAfiliados` + `subirDocumentos` + `AfiliacionesAxaArl`/`AfiliacionesSuraArl`).
- **Fase 3 (Recaudo y Confirmación):** Liquidación en vivo (`CalcularValorPago`) + emisión/confirmación/anulación controlada de recibos (`GestionPagos`, `ConfirmacionReciboPagos`, `AnulacionReciboPagos`) vinculada a `Payment` y `MonthlyObligation`.
- **Fase 4 (Planillas PILA e Incapacidades):** Generación/validación ARUS-SIMPLE y seguimiento de planillas (`GenerarPlanillaCompleta1`, `ConsultarPlanilla2025`, `ConsultarPagarPlanilla2025`) + radicación y seguimiento de incapacidades CIE-10 (`Tramites/*`).
