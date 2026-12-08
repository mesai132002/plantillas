# SING – Ayuntamiento de Veracruz (starter ejecutable)

Base modular para Sistema Integral de Nómina Gubernamental. Stack: PHP 8.3+, Laravel 12, PostgreSQL 16+, Sanctum, RBAC propio, Queue/Redis opcional.

> **Alcance real:** es un starter funcional para desarrollo e integración. No está certificado para producción ni sustituye validación jurídica, fiscal, presupuestal, bancaria, de seguridad social, CFDI/PAC ni pruebas de aceptación institucionales. Los conectores de banco, SAT/PAC y contabilidad se dejan como adaptadores; no se simula que un CFDI esté timbrado ni que un pago se haya dispersado.

## 1. Requisitos
- PHP 8.3+, Composer 2.7+
- PostgreSQL 16+
- Node 20+ (solo si se agrega frontend)
- Extensiones PHP: `pdo_pgsql`, `openssl`, `mbstring`, `tokenizer`, `xml`, `ctype`, `json`, `bcmath`

## 2. Instalación
```bash
cp .env.example .env
composer install
php artisan key:generate
# Crear DB y usuario PostgreSQL con privilegios mínimos
php artisan migrate --seed
php artisan serve
```
La cuenta demo se crea únicamente en entorno `local`:
- correo: `admin.sing@example.test`
- contraseña: `ChangeMe-Local-Only!`

Cambiar credenciales y eliminar el seeder de demostración antes de cualquier despliegue.

## 3. Docker PostgreSQL (opcional)
```bash
docker compose up -d db
```

## 4. Endpoints principales
Todas las rutas API, salvo login, requieren Sanctum y RBAC.
- `POST /api/login`
- `POST /api/logout`
- `GET /api/me`
- `GET|POST /api/departments`
- `GET|POST /api/employees`
- `POST /api/employees/{employee}/relationships`
- `POST /api/attendance/import`
- `GET /api/attendance`
- `POST /api/payroll/runs`
- `POST /api/payroll/runs/{run}/calculate`
- `POST /api/payroll/runs/{run}/submit`
- `POST /api/payroll/runs/{run}/approve`
- `POST /api/payroll/runs/{run}/lock`
- `POST /api/treasury/runs/{run}/bank-file`
- `POST /api/cfdi/runs/{run}/request`
- `POST /api/accounting/runs/{run}/post`

## 5. Asistencia: mapeo de los archivos entregados
Se conserva el catálogo del HTML:
| Código | Clave | Estatus |
|---:|---|---|
| 1 | A | Asistió |
| 2 | F | Falta |
| 3 | I | Incapacidad |
| 4 | C | Comisión |
| 5 | P | Pendiente |
| 6 | DF | Día festivo |
| 7 | B | Ya no está en departamento |
| 8 | D | Descanso 6° y 7° Día |
| 9 | V | Vacaciones |
| 10 | R | Retardo |
| 11 | DE | Día económico |

El Excel contiene 11 hojas: `Info`, `Plantilla_total`, `Plantilla_por_area`, `Capturas`, `Resumen_dia_area`, `Horarios`, `Festivos`, `Periodos`, `Tiempo_extra`, `Usuarios`, `Reportes`. La importación de asistencia acepta filas normalizadas JSON; convertir XLSX a JSON debe hacerse con un proceso de staging y validación, nunca importando nombres, matrículas, salarios o identificadores reales al ambiente de prueba.

Reglas:
- Unicidad por empleado-fecha-fuente; idempotencia por `source_key`.
- Si existen capturas RH y departamento para la misma persona/fecha, gana RH, pero se guarda la colisión en auditoría.
- `Pendiente` no genera incidencia de nómina.
- `Ya no está en departamento` es una alerta de adscripción, no una baja laboral.
- Las alertas por faltas/retardos son informativas; no generan baja ni descuento automático.
- Los códigos 2, 3, 4, 6, 8, 9 y 11 no se traducen por sí mismos a descuentos. El efecto depende de reglas autorizadas, convenio, expediente y aprobación.

## 6. Arquitectura
- `employees`: persona; `employment_relationships`: relación laboral histórica; `job_positions`: plaza/puesto; no confundir persona, plaza y adscripción.
- Nómina se calcula sobre snapshot de relación laboral, conceptos versionados y reglas efectivas por fecha.
- Cálculo en `PayrollEngine` con aritmética decimal BCMath.
- Aprobaciones segregadas: RH -> presupuesto/tesorería -> contabilidad -> autorización institucional.
- `payroll_runs` se bloquea antes de generar artefactos externos.
- Auditoría append-only lógica; exportación/replicación externa requerida para evidencia resistente a administradores privilegiados.

## 7. Fiscal y legal
No se codifican tasas ISR, UMA, topes, cuotas IPE/IMSS, salarios mínimos ni claves SAT. Deben cargarse como tablas/reglas versionadas con vigencia, fuente, aprobación y evidencia. Antes de producción validar Ley Estatal del Servicio Civil de Veracruz, Código Hacendario del Municipio de Veracruz, LGCG/CONAC, LISR/CFF/RMF y convenio/encuadramiento de seguridad social aplicable a cada persona. El complemento Nómina 1.2 / CFDI 4.0 debe generarse y timbrarse mediante proveedor autorizado/PAC y validarse contra catálogos vigentes del SAT.

## 8. Pruebas
```bash
php artisan test
```
Incluye pruebas del motor, precedencia RH, idempotencia y RBAC. Añadir pruebas de integración con PAC, banco, pólizas CONAC, concurrencia, recuperación y pentest antes de liberación.

## 9. Seguridad mínima para despliegue
- HTTPS, `APP_DEBUG=false`, secretos en Vault/KMS, cifrado de respaldos y volúmenes.
- MFA/SSO institucional, rotación de credenciales, política de contraseñas y bloqueo.
- Separar cuentas PostgreSQL de migración, aplicación, lectura y auditoría.
- Backups PITR; restauraciones probadas; objetivos RPO/RTO aprobados.
- No guardar CLABE ni cuentas bancarias en logs; cifrar campos sensibles y limitar su lectura.
- Revisión legal de aviso de privacidad, retención, derechos ARCO, transferencias y clasificación de datos.
