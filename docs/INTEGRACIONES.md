# Integraciones externas – contratos pendientes

## Importación de asistencia
La API recibe JSON normalizado con `employee_no`, `date`, `code`, `source`, `source_key`, `department_id`, `arrival_time`, `notes`. La conversión XLSX debe ser un job de staging con:
1. Detección de encabezados por hoja.
2. Validación de tipos/fechas y catálogo.
3. Mapeo de matrícula a `employee_no` por referencia protegida.
4. Reporte de filas rechazadas, sin escribir parcialmente.
5. Importación idempotente y bitácora.
No usar `NOMBRE` como llave. No cargar nómina ni salarios desde hoja de asistencia sin conciliación formal con fuente maestra de RH.

## Nómina / ISR / seguridad social
`PayrollConcept` es una base de conceptos. El motor de muestra solo soporta `fixed`, `percent_base`, `monthly_base_prorata`; **no calcula ISR legal ni cuotas de seguridad social**. Para producción incorporar un `TaxEngine` por vigencia y tipo de relación, con tablas SAT, subsidio, exenciones, topes, acumulados y redondeo oficial versionados. La cobertura IPE/IMSS debe resolverse por relación laboral y convenio vigente.

## Banco
Implementar `BankLayoutAdapter` por banco y versión; cifrar cuentas en reposo, separar autorizador y operador, firmar archivo, validar totales y guardar hash. El endpoint actual solo prepara lote sin generar archivo ni enviar fondos.

## CFDI
Implementar `PayrollCfdiAdapter` para construir XML CFDI 4.0 + complemento Nómina 1.2, validar XSD/catálogos SAT vigentes, enviar a PAC, persistir UUID/XML/respuesta y gestionar cancelaciones/sustituciones. El endpoint actual solo crea una solicitud pendiente.

## Contabilidad
Implementar `AccountingMapper` a cuentas y momentos contables del ente, clasificadores CONAC y conciliación presupuestal/contable. El endpoint actual no genera pólizas definitivas.
