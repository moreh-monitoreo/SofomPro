<?php

/*
| Respaldos diarios de la base de datos (php artisan backup:database, también corre con las tareas diarias).
| Ver docs/PLAN_CONTINUIDAD.md para la restauración.
*/
return [
    // Disco privado donde se guardan. Vacío: el disco de documentos (Firebase en producción). Nunca se usa "public".
    'disk' => env('BACKUP_DISK'),

    // Contraseña para cifrar los respaldos (AES-256-GCM). Guárdala también fuera del sistema: sin ella no se pueden restaurar.
    'password' => env('BACKUP_PASSWORD'),

    // Días que se conservan los respaldos; 0 = no borrar nunca.
    'keep_days' => (int) env('BACKUP_KEEP_DAYS', 35),
];
