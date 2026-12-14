<?php

/*
 * Mensajes de validación en español (2026-12-09, A2). config/app.php tiene locale «es»; sin este archivo los errores salían en inglés.
 * Solo las reglas que usan las pantallas; si una regla nueva sale en inglés, agregar aquí su mensaje (mismo nombre que en
 * vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php).
 */
return [
    'array' => 'El campo :attribute no es válido.',
    'boolean' => 'El campo :attribute debe ser sí o no.',
    'confirmed' => 'La confirmación de :attribute no coincide.',
    'current_password' => 'La contraseña no es correcta.',
    'date' => 'El campo :attribute no es una fecha válida.',
    'email' => 'El campo :attribute debe ser un correo válido.',
    'exists' => 'El valor elegido en :attribute no existe.',
    'in' => 'El valor elegido en :attribute no es válido.',
    'integer' => 'El campo :attribute debe ser un número entero.',
    'max' => [
        'numeric' => 'El campo :attribute no debe ser mayor que :max.',
        'string' => 'El campo :attribute no debe pasar de :max caracteres.',
        'file' => 'El archivo :attribute no debe pasar de :max KB.',
        'array' => 'El campo :attribute no debe tener más de :max elementos.',
    ],
    'min' => [
        'numeric' => 'El campo :attribute debe ser al menos :min.',
        'string' => 'El campo :attribute debe tener al menos :min caracteres.',
        'file' => 'El archivo :attribute debe tener al menos :min KB.',
        'array' => 'El campo :attribute debe tener al menos :min elementos.',
    ],
    'numeric' => 'El campo :attribute debe ser un número.',
    'required' => 'Falta el campo :attribute.',
    'string' => 'El campo :attribute debe ser texto.',
    'unique' => 'Ya existe una cuenta con ese :attribute.',

    'custom' => [
        'password' => [
            'confirmed' => 'Las dos contraseñas no coinciden.',
            'min' => 'La contraseña debe tener al menos :min caracteres.',
        ],
    ],

    'attributes' => [
        'email' => 'correo',
        'password' => 'contraseña',
        'actual' => 'contraseña actual',
        'nombre' => 'nombre',
        'activo' => 'cuenta activa',
        'roles' => 'roles',
        'roles.*' => 'rol',
        'areas' => 'áreas',
        'areas.*' => 'área',
        'captura' => 'puede capturar',
        'captura.*' => 'puede capturar',
        'motivo' => 'motivo',
        'datos_reales' => 'datos reales',
        'buscar' => 'buscar',
    ],
];
