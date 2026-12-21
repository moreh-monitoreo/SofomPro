<?php

namespace App\Services\Auditing;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Events\Dispatcher;

/**
 * Deja en la bitácora los eventos de acceso: inicios de sesión (correctos y fallidos), bloqueos por intentos,
 * cierres de sesión y restablecimientos de contraseña. Se registra en AppServiceProvider.
 */
class AuthenticationAuditSubscriber
{
    public function handleLogin(Login $event): void
    {
        $this->record('auth.login', $event->user, ['remember' => $event->remember]);
    }

    public function handleFailed(Failed $event): void
    {
        // Si el correo no existe no hay usuario; se guarda el correo intentado para poder detectar ataques
        $email = mb_substr((string) ($event->credentials['email'] ?? ''), 0, 120);
        $this->record('auth.login_failed', $event->user, null, $email !== '' ? "Correo: {$email}" : null);
    }

    public function handleLockout(Lockout $event): void
    {
        $email = mb_substr((string) $event->request->input('email', ''), 0, 120);
        $this->record('auth.lockout', User::where('email', $email)->first(), null, "Correo: {$email}");
    }

    public function handleLogout(Logout $event): void
    {
        if ($event->user) {
            $this->record('auth.logout', $event->user);
        }
    }

    public function handlePasswordReset(PasswordReset $event): void
    {
        $this->record('auth.password_reset', $event->user);
    }

    public function subscribe(Dispatcher $events): array
    {
        return [
            Login::class => 'handleLogin',
            Failed::class => 'handleFailed',
            Lockout::class => 'handleLockout',
            Logout::class => 'handleLogout',
            PasswordReset::class => 'handlePasswordReset',
        ];
    }

    private function record(string $action, $user, ?array $after = null, ?string $note = null): void
    {
        try {
            AuditLogger::record($action, $user instanceof User ? $user : null, after: $after, note: $note, userId: $user?->getAuthIdentifier());
        } catch (\Throwable $e) {
            // La bitácora nunca debe impedir que alguien entre o salga; el error queda en el log
            report($e);
        }
    }
}
