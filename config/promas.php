<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Datos de la empresa
    |--------------------------------------------------------------------------
    |
    | Se muestran en el aviso de privacidad, en los recibos de pago y en los correos.
    | Los datos legales deben capturarse en las variables de entorno.
    |
    */

    'name' => env('COMPANY_NAME', 'PROMÁS+'),
    'legal_name' => env('COMPANY_LEGAL_NAME'),
    'rfc' => env('COMPANY_RFC'),
    'address' => env('COMPANY_ADDRESS'),
    'phone' => env('COMPANY_PHONE'),
    'email' => env('COMPANY_EMAIL'),
    'privacy_email' => env('COMPANY_PRIVACY_EMAIL', env('COMPANY_EMAIL')),

    // Correo del equipo que recibe las citas y avisos del sitio
    'notification_email' => env('CONTACT_NOTIFICATION_EMAIL', env('COMPANY_EMAIL')),

    // Versión del texto de consentimiento; se guarda junto con la fecha en que cada cliente lo aceptó
    'consent_version' => '2026-10',

    // Días de gracia después del vencimiento antes de considerar una cuota en mora
    'overdue_grace_days' => (int) env('OVERDUE_GRACE_DAYS', 0),

    // Días antes del vencimiento en que se manda el recordatorio de pago al cliente (además del aviso el mismo día)
    'reminder_days_before' => (int) env('PAYMENT_REMINDER_DAYS_BEFORE', 3),

    // Las tareas diarias las dispara la primera visita al sitio después de esta hora (zona de APP_TIMEZONE),
    // sin necesidad de un cron en el servidor. Apagado en local para no mandar correos reales desde una máquina de desarrollo
    'daily_tasks_on_requests' => (bool) env('DAILY_TASKS_ON_REQUESTS', ! in_array(env('APP_ENV'), ['local', 'testing'], true)),
    'daily_tasks_at' => env('DAILY_TASKS_AT', '09:00'),

    // Ruta a LibreOffice (soffice) para convertir los contratos de Word a PDF con más fidelidad; si no está, se usa
    // el convertidor propio. Vacío: se busca "soffice" en el PATH del servidor.
    'libreoffice_binary' => env('LIBREOFFICE_BINARY'),

    // Facturación (CFDI) con Facturapi. Sin FACTURAPI_KEY las facturas se generan "por timbrar" y esperan.
    // Las claves del SAT las debe confirmar el contador.
    'cfdi' => [
        // Proveedor de timbrado: facturacenter (el mismo que usa Lexer) o facturapi
        'pac' => env('CFDI_PAC', 'facturacenter'),

        // FacturaCenter (servicio SOAP). Su certificado HTTPS está vencido, por eso el URL por defecto es http,
        // igual que en Lexer; cámbialo a https en cuanto lo renueven. Con modo de prueba se usa TimbrarTest.
        'facturacenter_url' => env('FACTURACENTER_URL', 'http://webservice.facturacenter.com.mx/Timbrado.svc'),
        'facturacenter_user' => env('FACTURACENTER_USER'),
        'facturacenter_password' => env('FACTURACENTER_PASSWORD'),
        'facturacenter_test' => (bool) env('FACTURACENTER_TEST', true),

        // Certificado de sello digital de la SOFOM (.cer y .key en base64) y la contraseña de la llave
        'csd_cer' => env('CFDI_CSD_CER_B64'),
        'csd_key' => env('CFDI_CSD_KEY_B64'),
        'csd_password' => env('CFDI_CSD_PASSWORD'),

        // Emisor: la SOFOM
        'issuer_rfc' => env('CFDI_ISSUER_RFC', env('COMPANY_RFC')),
        'issuer_name' => env('CFDI_ISSUER_NAME', env('COMPANY_LEGAL_NAME')),
        'issuer_regime' => env('CFDI_ISSUER_REGIME', '601'),

        'facturapi_key' => env('FACTURAPI_KEY'),
        'facturapi_url' => env('FACTURAPI_URL', 'https://www.facturapi.io/v2'),
        // Clave de producto o servicio del SAT para intereses y comisiones (c_ClaveProdServ)
        'product_key' => env('CFDI_PRODUCT_KEY'),
        'unit_key' => env('CFDI_UNIT_KEY', 'E48'),
        'series' => env('CFDI_SERIES', 'F'),
        // C.P. del domicilio fiscal de la SOFOM (lugar de expedición de la factura global)
        'issuer_zip' => env('CFDI_ISSUER_ZIP'),
        // Factura global mensual a "público en general" para quien no dio datos fiscales
        'global_enabled' => (bool) env('CFDI_GLOBAL_ENABLED', true),
    ],

    // Número de registro de cada contrato de adhesión en el RECA de CONDUSEF (se imprime en la carátula).
    // Vacío: se usa el número que viene en el encabezado de la plantilla (GenerateLoanDocumentsAction::RECA)
    'reca' => [
        'NORMAL' => env('RECA_PERSONAL'),
        'FUNERARIO' => env('RECA_GARANTIA'),
    ],

    // Unidad Especializada de Atención a Usuarios (UNE): aparece en estados de cuenta y recibe las alertas de quejas
    'une' => [
        'titular' => env('UNE_TITULAR'),
        'address' => env('UNE_ADDRESS', env('COMPANY_ADDRESS')),
        'phone' => env('UNE_PHONE', env('COMPANY_PHONE')),
        'email' => env('UNE_EMAIL', env('COMPANY_EMAIL')),
        'schedule' => env('UNE_SCHEDULE', 'Lunes a viernes de 9:00 a 17:00 h'),
        // Plazo para responder, en días hábiles (confirmar con el área legal)
        'response_business_days' => (int) env('UNE_RESPONSE_BUSINESS_DAYS', 30),
        // Aviso cuando a una queja le quedan estos días hábiles o menos
        'alert_business_days' => (int) env('UNE_ALERT_BUSINESS_DAYS', 5),
    ],

    // Prevención de lavado de dinero (los umbrales y criterios los debe confirmar el oficial de cumplimiento)
    'pld' => [
        // Operación relevante: pago en efectivo igual o mayor a este monto en dólares
        'relevant_usd' => (float) env('PLD_RELEVANT_USD', 7500),
        'usd_rate' => (float) env('PLD_USD_RATE', 18.5),
        // Inusual: un pago mayor a este múltiplo de la cuota mensual
        'unusual_payment_multiple' => (float) env('PLD_UNUSUAL_MULTIPLE', 3),
        // Inusual: liquidar o adelantar capital dentro de estos días desde el desembolso
        'early_payoff_days' => (int) env('PLD_EARLY_PAYOFF_DAYS', 90),
        // Inusual: tantos pagos en efectivo dentro de la ventana de días
        'cash_payments_count' => (int) env('PLD_CASH_PAYMENTS_COUNT', 3),
        'cash_payments_days' => (int) env('PLD_CASH_PAYMENTS_DAYS', 30),
        // Similitud mínima de nombre (0 a 1) para marcar una coincidencia contra listas
        'match_threshold' => (float) env('PLD_MATCH_THRESHOLD', 0.85),
        // Monto del crédito a partir del cual suma un punto de riesgo
        'high_amount' => (float) env('PLD_HIGH_AMOUNT', 8000),
        // Estados de mayor riesgo según la evaluación del oficial (separados por coma)
        'high_risk_states' => array_filter(array_map('trim', explode(',', (string) env('PLD_HIGH_RISK_STATES', '')))),
        // Documentos adicionales que se exigen a clientes de riesgo alto (separados por coma)
        'high_risk_documents' => array_filter(array_map('trim', explode(',', (string) env('PLD_HIGH_RISK_DOCUMENTS', 'Comprobante de ingresos')))),
        'ofac_sdn_url' => env('PLD_OFAC_SDN_URL', 'https://sanctionslistservice.ofac.treas.gov/api/PublicationPreview/exports/SDN.CSV'),
        'ofac_alt_url' => env('PLD_OFAC_ALT_URL', 'https://sanctionslistservice.ofac.treas.gov/api/PublicationPreview/exports/ALT.CSV'),
        'un_url' => env('PLD_UN_URL', 'https://scsanctions.un.org/resources/xml/en/consolidated.xml'),
        'sat_69b_url' => env('PLD_SAT_69B_URL', 'http://omawww.sat.gob.mx/cifras_sat/Documents/Listado_Completo_69-B.csv'),
        // Cada cuántas horas se actualizan las listas públicas (con las tareas diarias)
        'auto_refresh' => (bool) env('PLD_AUTO_REFRESH', true),
        'refresh_hours' => (int) env('PLD_REFRESH_HOURS', 20),
    ],

    // Verificación en dos pasos obligatoria para las cuentas del equipo (ver User::STAFF_ROLES)
    'two_factor_required' => (bool) env('TWO_FACTOR_REQUIRED', true),

    'recaptcha' => [
        'site_key' => env('RECAPTCHA_SITE_KEY'),
        'secret' => env('RECAPTCHA_SECRET_KEY'),
    ],
];
