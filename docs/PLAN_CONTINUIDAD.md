# Plan de Continuidad del Negocio (BCP) y Recuperación ante Desastres

Sistema de préstamos PROMÁS+ (SofomPro). Versión 1.0, diciembre 2026.
Responsable del plan: Administrador del sistema. Lo revisan y aprueban la Dirección y el Oficial de cumplimiento.
Se revisa una vez al año y cada vez que cambie la infraestructura.

---

## 1. Objetivos de recuperación

| Indicador | Meta | Cómo se cumple |
|---|---|---|
| **RPO** (datos que se pueden perder) | 24 horas como máximo | Respaldo diario cifrado de la base (`backup:database`) más los respaldos del proveedor de la base |
| **RTO** (tiempo para volver a operar) | 4 horas para cobrar y consultar; 1 día hábil para todo el sistema | Operación manual (sección 4) mientras se restablece |
| Plazos legales que **no** se pueden detener | Respuestas de la UNE, estados de cuenta y reportes a la Sociedad de Información Crediticia | Se atienden en papel o en correo y se capturan al volver (sección 4) |

## 2. Dependencias del sistema

| Componente | Proveedor | Qué pasa si falla | Respaldo o alternativa |
|---|---|---|---|
| Aplicación web | Railway | Nadie puede entrar al panel ni al portal | Operación manual; reinicio o redeploy en Railway |
| Base de datos MySQL | Railway | Igual que arriba; riesgo de pérdida de datos | Respaldo diario cifrado en Firebase y respaldos del proveedor |
| Documentos y expedientes | Firebase Storage (Google Cloud) | No se abren contratos ni expedientes | Los expedientes tienen sello de integridad; Google replica el bucket |
| Pagos con tarjeta | Stripe | El cliente no puede pagar en línea | Transferencia, depósito o efectivo en oficina |
| Timbrado de facturas | FacturaCenter (o Facturapi) | Las facturas no se timbran | Se acumulan "por timbrar" y se timbran solas al volver el servicio |
| Correo saliente | Proveedor SMTP | No salen recordatorios, acuses ni estados de cuenta | Avisos por teléfono o WhatsApp; los estados de cuenta quedan en el portal |
| Listas de PLD | OFAC y ONU (internet) | No se actualizan las listas | Se usan las del último día; se cotejan al volver |
| Internet de la oficina | Proveedor local | El equipo no entra al sistema | Datos móviles del celular como punto de acceso; si no, operación manual |

## 3. Roles durante una contingencia

| Rol | Quién | Qué hace |
|---|---|---|
| Líder de contingencia | Gerente | Declara la contingencia, avisa al equipo y decide cuándo volver a la operación normal |
| Responsable técnico | Administrador del sistema | Diagnostica, restaura y deja constancia en la bitácora de incidentes |
| Caja y cobranza | Asesores | Reciben pagos con el formato manual y los capturan al volver |
| UNE y cumplimiento | Oficial de cumplimiento | Vigila que no venzan plazos de quejas, aclaraciones ni reportes |

Directorio de emergencia: mantener impreso en la oficina, con teléfonos del equipo, soporte de Railway, Google Cloud, Stripe, el PAC y el proveedor de internet.

## 4. Escenarios y procedimientos

### 4.1 Se cae el internet de la oficina
1. Conectar la computadora a los datos móviles de un celular. El sistema funciona desde cualquier red, porque está en la nube.
2. Si no hay ninguna conexión, recibir los pagos con el **Formato de recibo manual** (folio consecutivo, fecha y hora, cliente, crédito, importe, forma de pago, referencia, firma de quien recibe y del cliente).
3. Al volver la conexión, capturar cada pago en el crédito con **su fecha real** (el campo "Fecha de pago" acepta fechas pasadas), anotar el folio del recibo manual en "Notas" y entregar el recibo del sistema al cliente.
4. El Gerente revisa que los recibos manuales coincidan con el corte de caja del día.

### 4.2 Se cae la aplicación (Railway)
1. Revisar `https://<dominio>/up`: si responde 500, la base de datos no contesta; si no responde, la aplicación está caída.
2. En el panel de Railway: revisar el estado del servicio y los logs, y reiniciar o volver a desplegar la última versión que funcionaba.
3. Mientras tanto, operar según 4.1, pasos 2 a 4.
4. Si la caída pasa de 4 horas, avisar a los clientes con pagos de ese día (teléfono o WhatsApp) que pueden pagar en oficina o por transferencia. El Gerente decide si se condonan los moratorios de ese día y lo anota en la bitácora de incidentes.

### 4.3 Se pierde o se daña la base de datos
1. Detener la aplicación para que no se escriban datos parciales.
2. Descargar el respaldo más reciente de `backups/AAAA/MM/` en el bucket privado de Firebase.
3. Descifrarlo en una computadora del equipo, con el proyecto instalado y la variable `BACKUP_PASSWORD`:
   ```
   php artisan backup:database --decrypt=db-AAAAMMDD-HHMMSS.sql.gz.enc
   gunzip db-AAAAMMDD-HHMMSS.sql.gz
   mysql -h <host> -P <puerto> -u <usuario> -p <base> < db-AAAAMMDD-HHMMSS.sql
   ```
4. Ejecutar `php artisan migrate --force` por si el respaldo es de una versión anterior.
5. Ejecutar `php artisan audit:verify` y `php artisan expedientes:verify` para confirmar la integridad.
6. Volver a capturar los movimientos que ocurrieron después del respaldo (recibos manuales, transferencias del estado de cuenta bancario y pagos de Stripe del panel de Stripe).

### 4.4 Firebase (documentos) no responde
1. Los contratos y expedientes no se pueden abrir. El resto del sistema sigue funcionando.
2. No volver a generar contratos ni borrar documentos hasta que vuelva el servicio.
3. Al volver, `php artisan expedientes:verify` confirma que ningún archivo cambió.

### 4.5 Stripe, el PAC o el correo no responden
- **Stripe**: indicar a los clientes que paguen por transferencia o en oficina. Los pagos que Stripe procese durante la falla llegan después por el webhook.
- **PAC**: no hay que hacer nada. Las facturas quedan "por timbrar" y se timbran en las tareas diarias o con el botón "Timbrar pendientes".
- **Correo**: los acuses de la UNE se entregan por teléfono, dictando el folio; los estados de cuenta quedan en el portal del cliente.

### 4.6 Incidente de seguridad (acceso indebido, robo de contraseña o de equipo)
1. Desactivar de inmediato la cuenta afectada (Administración > Usuarios). Sus sesiones se cierran solas.
2. Restablecer su verificación en dos pasos y pedirle una contraseña nueva.
3. Revisar la **Bitácora** (filtrar por usuario): inicios de sesión, intentos fallidos, consultas de expedientes y exportaciones.
4. Ejecutar `php artisan audit:verify` para confirmar que nadie alteró la bitácora.
5. Si se expusieron datos personales de clientes, el Oficial de cumplimiento evalúa el aviso a los titulares (LFPDPPP) y a las autoridades.
6. Si se sospecha que se filtró una llave (APP_KEY, base de datos, Firebase, Stripe o PAC), rotarla en el panel del proveedor y en las variables de Railway.

### 4.7 Ausencia del administrador del sistema
- Siempre debe haber **al menos dos** personas con rol de Administrador. El sistema impide quitar al último.
- Las credenciales de Railway, Google Cloud, Stripe, el PAC y `BACKUP_PASSWORD` se guardan en un gestor de contraseñas o en un sobre sellado bajo custodia de la Dirección.

## 5. Plazos regulatorios durante una contingencia

| Obligación | Qué hacer si el sistema no está disponible |
|---|---|
| Quejas y aclaraciones (UNE) | Recibirlas por teléfono o correo y dar un folio provisional en papel. Al volver, capturarlas con su **fecha de recepción real**, porque el plazo corre desde ese día |
| Aclaraciones abiertas | No hacer cobranza ni reportar como vencido lo aclarado (el sistema ya lo respeta al volver) |
| Estados de cuenta | Si no se generan en los 8 días naturales siguientes al corte, ejecutar `php artisan loans:statements` en cuanto vuelva el sistema |
| Reporte a la Sociedad de Información Crediticia | Ejecutar `php artisan credit-report:snapshot` al volver. Las fotos de cierre de mes se generan con la fecha de cierre, no con la del día en que se ejecuta |
| PLD: operaciones relevantes o inusuales | Anotarlas en papel y capturarlas al volver; los plazos de aviso a la UIF siguen corriendo |

## 6. Pruebas del plan

| Prueba | Frecuencia | Evidencia |
|---|---|---|
| Restaurar un respaldo en una base de prueba (sección 4.3) | Trimestral | Fecha, respaldo usado, tiempo que tomó y resultado de `audit:verify` |
| Simulacro de operación manual (4.1) | Semestral | Recibos manuales capturados y conciliados |
| Revisión de usuarios y roles activos | Trimestral | Lista de usuarios firmada por el Gerente |
| Revisar que las tareas diarias corren (respaldo, verificación de bitácora) | Mensual | Tabla `daily_task_runs` sin fallos |

## 7. Configuración que debe estar activa en producción

- [ ] `APP_ENV=production` y `APP_DEBUG=false`
- [ ] `SESSION_ENCRYPT=true` y `SESSION_SECURE_COOKIE=true`
- [ ] `DOCUMENTS_DISK=firebase`, nunca `public`: con `public` los documentos se pueden descargar sin iniciar sesión
- [ ] `BACKUP_PASSWORD` definido y guardado fuera del sistema
- [ ] `TWO_FACTOR_REQUIRED=true`
- [ ] Un servicio *cron* en Railway que ejecute `php artisan schedule:run` cada minuto. Así las tareas diarias (respaldo incluido) no dependen de que alguien visite el sitio
- [ ] Un monitor externo gratuito (por ejemplo UptimeRobot) que consulte `/up` cada 5 minutos y avise por correo o SMS
- [ ] Base de datos sin acceso público, o con contraseña robusta y lista de IP permitidas
- [ ] El usuario de base de datos de la aplicación sin permiso de `UPDATE`/`DELETE` sobre `audit_logs`, si el proveedor lo permite
