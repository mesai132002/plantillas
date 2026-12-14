<?php
// 2026-12-08: tablas en español. App\Models\User usa «usuarios»; los tokens para restablecer contraseña, «restablecimientos_contrasena».
return ['defaults'=>['guard'=>'web','passwords'=>'users'],'guards'=>['web'=>['driver'=>'session','provider'=>'users']],
 'providers'=>['users'=>['driver'=>'eloquent','model'=>App\Models\User::class]],'passwords'=>['users'=>['provider'=>'users','table'=>'restablecimientos_contrasena','expire'=>60,'throttle'=>60]],
 'password_timeout'=>10800];
