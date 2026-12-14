<?php
return [
 'default'=>env('DB_CONNECTION','pgsql'),
 'connections'=>[
  'pgsql'=>['driver'=>'pgsql','url'=>env('DB_URL'),'host'=>env('DB_HOST','127.0.0.1'),'port'=>env('DB_PORT','5432'),
   'database'=>env('DB_DATABASE','plantillas'),'username'=>env('DB_USERNAME','plantillas'),'password'=>env('DB_PASSWORD',''),
   'charset'=>'utf8','prefix'=>'','prefix_indexes'=>true,'search_path'=>'public','sslmode'=>'prefer'],
  // 2026-12-07: la base OFICIAL (192.168.5.197, base «plantillas»), solo en la laptop, como en SIMIT. Sirve para revisarla sin
  // cambiar el .env:  herd php artisan db:show --database=pgsql_oficial . En el servidor NO se ponen las OFICIAL_DB_*.
  'pgsql_oficial'=>['driver'=>'pgsql','host'=>env('OFICIAL_DB_HOST'),'port'=>env('OFICIAL_DB_PORT','5432'),
   'database'=>env('OFICIAL_DB_DATABASE','plantillas'),'username'=>env('OFICIAL_DB_USERNAME'),'password'=>env('OFICIAL_DB_PASSWORD',''),
   'charset'=>'utf8','prefix'=>'','prefix_indexes'=>true,'search_path'=>'public','sslmode'=>'prefer'],
 ],
 // 2026-12-08: también la tabla de control de migraciones va en español.
 'migrations'=>['table'=>'migraciones','update_date_on_publish'=>true],
];
