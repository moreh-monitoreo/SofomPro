<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Registro inmutable de quién hizo qué y cuándo; no se edita ni se borra desde la aplicación. */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'action', 'loan_id', 'subject_type', 'subject_id', 'before', 'after', 'note', 'ip', 'prev_hash', 'hash', 'created_at'];

    protected $casts = ['before' => 'array', 'after' => 'array', 'created_at' => 'datetime'];

    /** Acciones registradas y su descripción para el administrador. */
    public const ACTIONS = [
        'loan.submitted' => 'El cliente envió la solicitud',
        'loan.validation_started' => 'Pasó a validación',
        'loan.validated' => 'Validó la solicitud (Buró y PLD)',
        'loan.approved' => 'Aprobó la solicitud',
        'loan.rejected' => 'Rechazó la solicitud',
        'loan.conditions_changed' => 'Cambió monto o plazo',
        'loan.disbursed' => 'Registró el desembolso',
        'loan.plan_saved' => 'Guardó el plan de pagos',
        'payment.registered' => 'Registró un pago',
        'payment.reverted' => 'Revirtió un pago',
        'payment.reconciled' => 'Concilió un pago con el banco',
        'cash.closed' => 'Cerró el corte de caja',
        'collection.recorded' => 'Registró una gestión de cobranza',
        'collection.assigned' => 'Asignó gestor de cobranza',
        'collection.promise_broken' => 'Promesa de pago incumplida',
        'document.uploaded' => 'Subió un documento',
        'document.deleted' => 'Eliminó un documento',
        'document.integrity_failed' => 'Documento alterado o faltante en un expediente',
        'expediente.sealed' => 'Selló el expediente',
        'expediente.exported' => 'Descargó el expediente completo',
        'document.converted' => 'Generó el PDF de un documento',
        'invoice.created' => 'Generó una factura por timbrar',
        'invoice.stamped' => 'Timbró una factura',
        'invoice.cancel_requested' => 'Pidió cancelar una factura',
        'invoice.cancelled' => 'Canceló una factura',
        'customer.fiscal_updated' => 'Actualizó los datos fiscales del cliente',
        'complaint.created' => 'Registró una queja o aclaración (UNE)',
        'complaint.responded' => 'Respondió una queja o aclaración (UNE)',
        'pld.match_found' => 'Posible coincidencia en listas de PLD',
        'pld.match_resolved' => 'Resolvió una coincidencia en listas de PLD',
        'pld.alert_raised' => 'Alerta de PLD',
        'pld.alert_resolved' => 'Dictaminó una alerta de PLD',
        'pld.risk_changed' => 'Cambió el grado de riesgo del cliente',
        'report_settings.updated' => 'Cambió parámetros de reportes (reservas, contabilidad o regulatorios)',
        'report_settings.validated' => 'Marcó como validados los parámetros de reportes',
        'journal_entry.created' => 'Registró una póliza contable manual',
        'journal_entry.deleted' => 'Eliminó una póliza contable manual',
        'account.invited' => 'Envió invitación de cuenta',
        'product.updated' => 'Cambió un producto o tasa',
        'user.created' => 'Dio de alta a un usuario',
        'user.updated' => 'Cambió nombre o rol de un usuario',
        'user.invited' => 'Envió invitación a un usuario',
        'user.deactivated' => 'Desactivó a un usuario',
        'user.reactivated' => 'Reactivó a un usuario',
        'user.two_factor_reset' => 'Restableció la verificación en dos pasos',
        'report_settings.updated' => 'Cambió parámetros (reportes o PLD)',
        'report_settings.validated' => 'Marcó como validados los parámetros (reportes o PLD)',
        'pld.kyc_reviewed' => 'Revisó y actualizó el expediente de identificación del cliente',
        'pld.kyc_form_downloaded' => 'Descargó un formato de conocimiento del cliente',
        'pld.kyc_form_stored' => 'Guardó el formato de conocimiento del cliente en el expediente',
        'pld.enhanced_review' => 'Registró la debida diligencia reforzada (formato KYC reforzado)',
        'pld.committee_appointed' => 'Dio de alta a un integrante del comité de cumplimiento',
        'pld.committee_removed' => 'Dio de baja a un integrante del comité de cumplimiento',
        'pld.committee_notified' => 'Registró el aviso a la autoridad de un cambio en el comité',
        'pld.committee_session' => 'Registró una sesión del comité de cumplimiento',
        'pld.alert_reported' => 'Registró la presentación de un reporte de PLD a la autoridad',
        'pld.customer_suspended' => 'Suspendió las operaciones con un cliente por coincidencia en listas',
        'pld.customer_unsuspended' => 'Levantó la suspensión de operaciones de un cliente',
        'pld.quarterly_filed' => 'Registró la presentación del reporte trimestral de operaciones relevantes',
        'pld.program_document' => 'Subió una versión de un documento del programa de PLD',
        'pld.training_recorded' => 'Registró una capacitación de PLD del personal',
        // Accesos y autenticación
        'auth.login' => 'Inició sesión',
        'auth.login_failed' => 'Intento fallido de inicio de sesión',
        'auth.lockout' => 'Cuenta bloqueada temporalmente por intentos fallidos',
        'auth.logout' => 'Cerró sesión',
        'auth.password_changed' => 'Cambió su contraseña',
        'auth.password_reset' => 'Restableció su contraseña con el enlace de correo',
        'auth.two_factor_enabled' => 'Activó la verificación en dos pasos',
        'auth.two_factor_verified' => 'Confirmó su identidad con el segundo factor',
        'auth.two_factor_failed' => 'Código de verificación en dos pasos incorrecto',
        'auth.recovery_code_used' => 'Entró con un código de recuperación',
        'auth.recovery_codes_regenerated' => 'Generó nuevos códigos de recuperación',
        // Consulta de información confidencial
        'customer.viewed' => 'Consultó el expediente de un cliente',
        'document.viewed' => 'Abrió un documento del expediente',
        'statement.downloaded' => 'Descargó un estado de cuenta',
        'receipt.downloaded' => 'Descargó un recibo de pago',
        'invoice.downloaded' => 'Descargó una factura',
        'data.exported' => 'Exportó información (CSV)',
        'backup.created' => 'Respaldo de la base de datos',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function update(array $attributes = [], array $options = [])
    {
        throw new \LogicException('La bitácora de auditoría no se puede modificar.');
    }

    public function delete()
    {
        throw new \LogicException('La bitácora de auditoría no se puede borrar.');
    }
}
