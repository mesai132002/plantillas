<?php
return [
 'name'=>env('APP_NAME','Plantillas'),'env'=>env('APP_ENV','production'),'debug'=>(bool)env('APP_DEBUG',false),
 'url'=>env('APP_URL','http://localhost'),'timezone'=>env('APP_TIMEZONE','America/Mexico_City'),
 'locale'=>'es','fallback_locale'=>'en','faker_locale'=>'es_MX','key'=>env('APP_KEY'),
 'cipher'=>'AES-256-CBC','maintenance'=>['driver'=>'file'],
];
