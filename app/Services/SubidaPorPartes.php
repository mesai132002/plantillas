<?php

namespace App\Services;

use App\Models\User;
use DomainException;

/**
 * Subir un archivo grande en partes (2026-12-21, A8b). PHP en la laptop (Herd) y en el servidor deja subir 2 MB por archivo
 * (upload_max_filesize) y el Excel de RH pesa ~18 MB. En vez de cambiar php.ini (en el servidor compartido no se puede), la página
 * (public/js/tablero-ui.js, parte 10) manda el archivo en pedazos de 1 MB, uno tras otro, y aquí se vuelven a juntar.
 *
 * Dónde: storage/app/privado/subidas/{usuario}-{id}.parte mientras llega; al llegar la última, {usuario}-{id}.xlsx (+ .json con el
 * nombre original). Cada subida es de quien la hizo (el id lleva el número de la cuenta). Lo que tenga más de un día se borra solo.
 * El archivo es temporal: la pantalla lo borra al aplicar o descartar. storage/ no va a git.
 * 2026-12-22: lo que se va a cargar se guarda en partes chicas ({usuario}-{id}.p0001.json…) y la pantalla las carga una por petición
 * (Web\ImportacionRhController@asistenciasAplicar); cada una se borra al cargarse. conCandado() evita dos cargas a la vez de lo mismo.
 */
class SubidaPorPartes
{
    public const PARTE_MAX = 1024 * 1024 + 1024;    // 1 MB por pedazo (y un poco de holgura)

    public const TOTAL_MAX = 80 * 1024 * 1024;      // 80 MB por archivo

    public static function carpeta(): string
    {
        $dir = storage_path('app/privado/subidas');
        if (! is_dir($dir)) {
            mkdir($dir, 0770, true);
        }

        return $dir;
    }

    /**
     * Agrega un pedazo. Los pedazos llegan en orden (0, 1, 2…). Regresa true cuando llegó el último y el archivo quedó completo.
     */
    public function agregar(User $u, string $id, int $parte, int $partes, string $nombre, string $bytes): bool
    {
        if (! preg_match('/^[a-f0-9]{32}$/', $id) || $partes < 1 || $partes > intdiv(self::TOTAL_MAX, 1024 * 1024) + 1 || $parte < 0 || $parte >= $partes) {
            throw new DomainException('La subida no es válida: vuelve a elegir el archivo.');
        }
        if (strlen($bytes) === 0 || strlen($bytes) > self::PARTE_MAX) {
            throw new DomainException('Un pedazo del archivo llegó vacío o demasiado grande: vuelve a intentarlo.');
        }
        $base = self::carpeta()."/{$u->id}-{$id}";
        if ($parte === 0) {
            $this->limpiarViejas();
            @unlink("{$base}.parte");
            file_put_contents("{$base}.json", json_encode(['nombre' => mb_substr(basename($nombre), 0, 200), 'siguiente' => 0, 'partes' => $partes]));
        }
        $meta = is_file("{$base}.json") ? json_decode((string) file_get_contents("{$base}.json"), true) : null;
        if (! $meta || ($meta['siguiente'] ?? -1) !== $parte || ($meta['partes'] ?? 0) !== $partes) {
            throw new DomainException('Los pedazos del archivo llegaron desordenados: vuelve a intentarlo.');
        }
        file_put_contents("{$base}.parte", $bytes, FILE_APPEND);
        if (filesize("{$base}.parte") > self::TOTAL_MAX) {
            $this->borrar($u, $id);
            throw new DomainException('El archivo pesa más de '.intdiv(self::TOTAL_MAX, 1024 * 1024).' MB.');
        }
        $meta['siguiente'] = $parte + 1;
        file_put_contents("{$base}.json", json_encode($meta));
        if ($parte + 1 < $partes) {
            return false;
        }
        $h = fopen("{$base}.parte", 'rb');
        $firma = fread($h, 4);
        fclose($h);
        if ($firma !== "PK\x03\x04") {
            $this->borrar($u, $id);
            throw new DomainException('El archivo no es un Excel (.xlsx).');
        }
        rename("{$base}.parte", "{$base}.xlsx");

        return true;
    }

    /** Guarda como subida un archivo que llegó entero (formulario normal, archivos chicos). Regresa su id. */
    public function guardarEntero(User $u, string $ruta, string $nombre): string
    {
        $id = bin2hex(random_bytes(16));
        $base = self::carpeta()."/{$u->id}-{$id}";
        copy($ruta, "{$base}.xlsx");
        file_put_contents("{$base}.json", json_encode(['nombre' => mb_substr(basename($nombre), 0, 200)]));
        $this->limpiarViejas();

        return $id;
    }

    /** @return ?array{ruta:string, nombre:string} el archivo completo de esa subida (de esa cuenta), o null */
    public function archivo(User $u, string $id): ?array
    {
        if (! preg_match('/^[a-f0-9]{32}$/', $id)) {
            return null;
        }
        $base = self::carpeta()."/{$u->id}-{$id}";
        if (! is_file("{$base}.xlsx")) {
            return null;
        }
        $meta = is_file("{$base}.json") ? json_decode((string) file_get_contents("{$base}.json"), true) : [];

        return ['ruta' => "{$base}.xlsx", 'nombre' => $meta['nombre'] ?? 'archivo.xlsx'];
    }

    /** Datos extra de la subida (p. ej. el resumen de la revisión), junto a su archivo. */
    public function guardarDatos(User $u, string $id, string $clave, array $datos): void
    {
        $archivo = self::carpeta()."/{$u->id}-{$id}.json";
        $meta = is_file($archivo) ? (json_decode((string) file_get_contents($archivo), true) ?: []) : [];
        $meta[$clave] = $datos;
        file_put_contents($archivo, json_encode($meta, JSON_UNESCAPED_UNICODE));
    }

    public function datos(User $u, string $id, string $clave): ?array
    {
        $archivo = self::carpeta()."/{$u->id}-{$id}.json";
        if (! preg_match('/^[a-f0-9]{32}$/', $id) || ! is_file($archivo)) {
            return null;
        }

        return (json_decode((string) file_get_contents($archivo), true) ?: [])[$clave] ?? null;
    }

    /** Borra el Excel (los datos de la revisión se quedan hasta que se limpian solos, para enseñar el resultado). */
    public function borrarArchivo(User $u, string $id): void
    {
        if (preg_match('/^[a-f0-9]{32}$/', $id)) {
            @unlink(self::carpeta()."/{$u->id}-{$id}.xlsx");
            @unlink(self::carpeta()."/{$u->id}-{$id}.parte");
        }
    }

    public function borrar(User $u, string $id): void
    {
        $this->borrarArchivo($u, $id);
        if (preg_match('/^[a-f0-9]{32}$/', $id)) {
            foreach ($this->partes($u, $id) as $n) {
                $this->borrarParte($u, $id, $n);
            }
            @unlink(self::carpeta()."/{$u->id}-{$id}.json");
        }
    }

    // ─────────────── lo que falta por cargar, en partes (2026-12-22) ───────────────

    public function guardarParte(User $u, string $id, int $n, array $datos): void
    {
        file_put_contents($this->rutaParte($u, $id, $n), json_encode($datos, JSON_UNESCAPED_UNICODE));
    }

    /** @return list<int> los números de las partes que faltan por cargar, en orden */
    public function partes(User $u, string $id): array
    {
        if (! preg_match('/^[a-f0-9]{32}$/', $id)) {
            return [];
        }
        $n = array_map(fn ($f) => (int) substr(basename($f, '.json'), -4), glob(self::carpeta()."/{$u->id}-{$id}.p*.json") ?: []);
        sort($n);

        return $n;
    }

    public function leerParte(User $u, string $id, int $n): ?array
    {
        $ruta = $this->rutaParte($u, $id, $n);

        return is_file($ruta) ? json_decode((string) file_get_contents($ruta), true) : null;
    }

    public function borrarParte(User $u, string $id, int $n): void
    {
        @unlink($this->rutaParte($u, $id, $n));
    }

    private function rutaParte(User $u, string $id, int $n): string
    {
        return self::carpeta()."/{$u->id}-{$id}.p".str_pad((string) $n, 4, '0', STR_PAD_LEFT).'.json';
    }

    /**
     * Corre $hacer solo si nadie más está con esa subida (dos pestañas, o una petición que el servidor web cortó pero sigue
     * trabajando). Regresa lo que regrese $hacer, o null si está ocupada.
     */
    public function conCandado(User $u, string $id, callable $hacer): mixed
    {
        if (! preg_match('/^[a-f0-9]{32}$/', $id)) {
            return null;
        }
        $h = fopen(self::carpeta()."/{$u->id}-{$id}.candado", 'c');
        if (! $h || ! flock($h, LOCK_EX | LOCK_NB)) {
            return null;
        }
        try {
            return $hacer();
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /** Las cargas de esa cuenta que se quedaron a medias: [id => nombre del archivo]. */
    public function aMedias(User $u): array
    {
        $out = [];
        foreach (glob(self::carpeta()."/{$u->id}-*.json") ?: [] as $f) {
            if (! preg_match('/-([a-f0-9]{32})\.json$/', $f, $m)) {
                continue;
            }
            $datos = json_decode((string) file_get_contents($f), true) ?: [];
            if (isset($datos['progreso']) && ! isset($datos['resultado']) && $this->partes($u, $m[1])) {
                $out[$m[1]] = (string) ($datos['nombre'] ?? 'archivo.xlsx');
            }
        }

        return $out;
    }

    private function limpiarViejas(): void
    {
        foreach (glob(self::carpeta().'/*') ?: [] as $f) {
            if (is_file($f) && filemtime($f) < time() - 86400) {
                @unlink($f);
            }
        }
    }
}
