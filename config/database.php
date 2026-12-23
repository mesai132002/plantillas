<?php
return [
 'default'=>env('DB_CONNECTION','pgsql'),
 'connections'=>[
  'pgsql'=>['driver'=>'pgsql','url'=>env('DB_URL'),'host'=>env('DB_HOST','127.0.0.1'),'port'=>env('DB_PORT','5432'),
   'database'=>env('DB_DATABASE','plantillas'),'username'=>env('DB_USERNAME','plantillas'),'password'=>env('DB_PASSWORD',''),
   'charset'=>'utf8','prefix'=>'','prefix_indexes'=>true,'search_path'=>'public','sslmode'=>'prefer'],
  // 2026-12-07: la base OFICIAL (desde 2026-12-23, la de 10.10.20.13, base «plantillas»), solo en la laptop, como en SIMIT. Sirve para revisarla sin
  // cambiar el .env:  herd php artisan db:show --database=pgsql_oficial . En el servidor NO se ponen las OFICIAL_DB_*.
  'pgsql_oficial'=>['driver'=>'pgsql','host'=>env('OFICIAL_DB_HOST'),'port'=>env('OFICIAL_DB_PORT','5432'),
   'database'=>env('OFICIAL_DB_DATABASE','plantillas'),'username'=>env('OFICIAL_DB_USERNAME'),'password'=>env('OFICIAL_DB_PASSWORD',''),
   'charset'=>'utf8','prefix'=>'','prefix_indexes'=>true,'search_path'=>'public','sslmode'=>'prefer'],
  // 2026-12-23: la base del servidor de REVISIÓN (192.168.5.197), también solo en la laptop. Los cambios llegan primero ahí
  // (--database=pgsql_revision) y después a pgsql_oficial. Las dos se llaman «plantillas»: el candado contra borrar las cubre.
  'pgsql_revision'=>['driver'=>'pgsql','host'=>env('REVISION_DB_HOST'),'port'=>env('REVISION_DB_PORT','5433'),
   'database'=>env('REVISION_DB_DATABASE','plantillas'),'username'=>env('REVISION_DB_USERNAME'),'password'=>env('REVISION_DB_PASSWORD',''),
   'charset'=>'utf8','prefix'=>'','prefix_indexes'=>true,'search_path'=>'public','sslmode'=>'prefer'],
 ],
 // 2026-12-08: también la tabla de control de migraciones va en español.
 'migrations'=>['table'=>'migraciones','update_date_on_publish'=>true],
];
