# Modelo lógico
- Identidad: `employees`; identificador interno no equivale a CURP/RFC.
- Plaza: `job_positions`; adscripción temporal y régimen: `employment_relationships`.
- Asistencia: `attendance_codes`, `attendance_records`; se conserva fuente RH/departamento.
- Nómina: `payroll_periods`, `payroll_concepts` versionados, `payroll_runs`, `payroll_items`, `payroll_item_lines`.
- Salidas: `bank_batches`, `cfdi_documents`, `accounting_entries`.
- Seguridad: `users`, `roles`, `permissions`, relaciones RBAC y `audit_events`.
Los importes se guardan como `numeric/decimal`, nunca float. Los cambios salariales deben ser efectivos por fecha; ampliar con tabla de historial salarial antes de producción.
