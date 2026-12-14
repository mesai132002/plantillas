# Plantillas — H. Ayuntamiento de Veracruz

Aplicación interna del H. Ayuntamiento de Veracruz (Laravel 12, PHP 8.4, PostgreSQL). Repositorio **privado**.

> El diseño funcional, el modelo de datos y las reglas de negocio no se documentan en este repositorio: los tiene el responsable
> del proyecto. Aquí solo va lo necesario para instalarlo y probarlo. (2026-12-08: antes había aquí y en `docs/` una descripción
> de la arquitectura; se retiró del repositorio.)

## Requisitos
- PHP **8.4** con `pdo_pgsql`, `pgsql`, `bcmath`, `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `curl`, `fileinfo`.
- Composer 2 y PostgreSQL 16 o superior. Solo PostgreSQL.

## Instalación local
```bash
cp .env.example .env          # llenar DB_PASSWORD y el nombre de tu base personal
composer install
php artisan key:generate
php artisan migrate --seed    # SOLO en tu base personal: crea datos sintéticos y una cuenta de demostración
```
La cuenta de demostración se crea únicamente con `APP_ENV=local`: `admin.demo@example.test` / `ChangeMe-Local-Only!`.
Nunca correr `DatabaseSeeder` en una base compartida u oficial: ahí solo `php artisan db:seed --class=CatalogosSeeder`.

## Pruebas
```bash
php vendor/bin/phpunit --testdox
```
`phpunit.xml` fuerza la base local `plantillas_test` en `127.0.0.1` (las pruebas borran y rehacen sus tablas). Crearla una vez:
`psql -h 127.0.0.1 -U postgres -c "CREATE DATABASE plantillas_test ENCODING 'UTF8' TEMPLATE template0;"`

## Seguridad mínima
- `APP_DEBUG=false` fuera de la laptop; el `.env` nunca va a git.
- Nunca subir respaldos (`*.dump`), Excel ni CSV con datos de personal (`.gitignore` los excluye).
- Los datos de prueba son sintéticos (`SYN-…`, «PERSONA SINTETICA»).
