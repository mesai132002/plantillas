<?php

namespace App\Domains\Personal\Enums;

/** Periodicidad de pago (2026-12-08, de «etapas 1-8»). Días por periodo: a validar con el reglamento del Ayuntamiento. */
enum Periodicidad: string
{
    case Semanal = 'semanal';
    case Quincenal = 'quincenal';
    case Mensual = 'mensual';

    public function diasPeriodo(): int
    {
        return match ($this) {
            self::Semanal => 7,
            self::Quincenal => 15,
            self::Mensual => 30,
        };
    }
}
