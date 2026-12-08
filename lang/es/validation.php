<?php

return [
    'required' => 'El campo :attribute es obligatorio.',
    'boolean' => 'Selecciona un valor válido para :attribute.',
    'integer' => 'El campo :attribute debe ser un número entero.',
    'numeric' => 'El campo :attribute debe ser numérico.',
    'email' => 'Ingresa un correo electrónico válido.',
    'exists' => 'La opción elegida para :attribute no está disponible.',
    'unique' => 'Ya existe un registro con este valor para :attribute.',
    'string' => 'El campo :attribute debe ser texto.',
    'date' => 'Ingresa una fecha válida en :attribute.',
    'before' => 'La fecha de :attribute debe ser anterior a :date.',
    'in' => 'Selecciona una opción válida para :attribute.',
    'regex' => 'El formato de :attribute no es válido.',
    'between' => ['numeric' => 'El campo :attribute debe estar entre :min y :max.'],
    'max' => ['string' => 'El campo :attribute admite hasta :max caracteres.'],
    'min' => ['string' => 'El campo :attribute requiere al menos :min caracteres.'],
    'confirmed' => 'La confirmación de :attribute no coincide.',
    'current_password' => 'La contraseña actual no es correcta.',
    'attributes' => ['password' => 'contraseña', 'name' => 'nombre', 'email' => 'correo'],
];
