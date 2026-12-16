<?php

declare(strict_types=1);

namespace App\Services;

use App\Controllers\KlinqController;
use App\Controllers\OfficeController;
use App\Security\Auth;
use App\Security\Csrf;
use App\Security\Session;
use App\Security\SsoAuth;
use Closure;
use RuntimeException;

/**
 * Manuelle Active-Directory-Anmeldung (und Abmeldung) ueber das Intranet-
 * Anmeldefenster in der Fusszeile. Prueft Benutzername und Passwort gegen eine
 * gewaehlte aktive Identitaetsquelle und uebernimmt den passenden
 * Telefonbucheintrag in die Intranet-Sitzung.
 */
final class AdLoginService
{
    private const ATTEMPTS_KEY = '_ad_login_attempts';
    private const LOCKED_UNTIL = '_ad_login_locked_until';
    private const MAX_ATTEMPTS = 5;
    private const LOCK_SECONDS = 300;

    /**
     * @param (Closure(array<string,mixed>,string,string):bool)|null $verifyPassword
     */
    public function __construct(
        private readonly IdentitySourceService $sources,
        private readonly SsoAuth $sso,
        private readonly Auth $auth,
        private readonly ?Closure $verifyPassword = null
    ) {
    }

    /**
     * Aktive, vollstaendig konfigurierte Identitaetsquellen fuer die Auswahl im
     * Anmeldefenster (ohne Zugangsdaten oder Serverdetails).
     *
     * @return list<array{id:int,key:string,label:string}>
     */
    public function availableSources(): array
    {
        $result = [];
        foreach ($this->sources->configs(true) as $config) {
            if (!IdentitySourceService::isConfigured($config)) {
                continue;
            }

            $result[] = [
                'id' => (int) ($config['id'] ?? 0),
                'key' => (string) ($config['key'] ?? ''),
                'label' => (string) ($config['label'] ?? 'Hauptquelle'),
            ];
        }

        return $result;
    }

    /**
     * Authentifiziert den Benutzer gegen die gewaehlte Identitaetsquelle und
     * wechselt die Intranet-Sitzung auf das entsprechende Konto.
     *
     * @return array{status:string,http_status:int,message:string,user?:array<string,mixed>}
     */
    public function login(?int $sourceId, string $rawUsername, string $password): array
    {
        if ($this->sso->isFake()) {
            return [
                'status' => 'error',
                'http_status' => 409,
                'message' => 'Im Testmodus (SSO_FAKE_USER) ist kein Benutzerwechsel möglich.',
            ];
        }

        if ($this->isLockedOut()) {
            return [
                'status' => 'error',
                'http_status' => 429,
                'message' => 'Zu viele fehlgeschlagene Anmeldeversuche. Bitte in ' . $this->lockedForSeconds() . ' Sekunden erneut versuchen.',
            ];
        }

        $config = $sourceId !== null ? $this->findConfiguredSource($sourceId) : null;
        if ($config === null) {
            return [
                'status' => 'error',
                'http_status' => 422,
                'message' => 'Bitte eine gültige Identitätsquelle auswählen.',
            ];
        }

        $username = SsoAuth::normalizeUsername($rawUsername);
        if ($username === null || $password === '') {
            return [
                'status' => 'error',
                'http_status' => 422,
                'message' => 'Bitte Benutzername und Passwort eingeben.',
            ];
        }

        if (strlen($password) > 4096) {
            $this->registerFailedAttempt();

            return [
                'status' => 'error',
                'http_status' => 401,
                'message' => 'Benutzername oder Passwort ist ungültig.',
            ];
        }

        try {
            $verified = $this->checkPassword($config, $username, $password);
        } catch (RuntimeException $exception) {
            app_logger()->warning('AD-Anmeldung nicht möglich (Verzeichnis nicht verfügbar).', [
                'source' => (string) ($config['label'] ?? ''),
                'error' => $exception->getMessage(),
            ]);

            $message = str_contains($exception->getMessage(), 'TLS')
                ? 'Für diese Identitätsquelle ist eine Anmeldung mit Passwort nur mit aktivem LDAP-TLS und Zertifikatsprüfung möglich.'
                : 'Die Anmeldung am Active Directory ist derzeit nicht verfügbar.';

            return [
                'status' => 'error',
                'http_status' => 503,
                'message' => $message,
            ];
        }

        if (!$verified) {
            $this->registerFailedAttempt();
            app_logger()->warning('AD-Anmeldung fehlgeschlagen.', [
                'username' => $username,
                'source' => (string) ($config['label'] ?? ''),
            ]);

            return [
                'status' => 'error',
                'http_status' => 401,
                'message' => 'Benutzername oder Passwort ist ungültig.',
            ];
        }

        $this->clearAttempts();

        $user = $this->sso->resolveIdentity($username, (string) ($config['key'] ?? ''));
        if ($user === null) {
            app_logger()->info('AD-Anmeldung ohne passenden Telefonbucheintrag.', [
                'username' => $username,
                'source' => (string) ($config['label'] ?? ''),
            ]);

            return [
                'status' => 'error',
                'http_status' => 403,
                'message' => 'Die Anmeldung war erfolgreich, das Konto ist im Telefonbuch dieser Identitätsquelle jedoch nicht vorhanden oder inaktiv.',
            ];
        }

        $this->clearUserSessionState();
        $this->sso->remember($user, true);
        Csrf::rotate();

        app_logger()->info('AD-Anmeldung erfolgreich.', [
            'username' => $user['username'],
            'source' => (string) ($config['label'] ?? ''),
        ]);

        return [
            'status' => 'success',
            'http_status' => 200,
            'message' => 'Angemeldet als ' . $user['display_name'] . '.',
            'user' => $user,
        ];
    }

    /**
     * Meldet den aktuellen Intranet-Benutzer ab und unterdrueckt den
     * automatischen Windows-SSO-Ruecksprung fuer die laufende Sitzung.
     *
     * @return array{status:string,http_status:int,message:string}
     */
    public function logout(): array
    {
        if ($this->sso->isFake()) {
            return [
                'status' => 'error',
                'http_status' => 409,
                'message' => 'Im Testmodus (SSO_FAKE_USER) kann die Anmeldung nicht beendet werden.',
            ];
        }

        $this->clearUserSessionState();
        $this->sso->forget();
        // Markiert den automatischen SSO-Versuch als erledigt, damit die
        // naechste Seite nicht sofort wieder per Kerberos/NTLM anmeldet.
        Session::put(SsoAuth::ATTEMPT_KEY, time());
        Session::regenerate();
        Csrf::rotate();

        app_logger()->info('Intranet-Benutzer abgemeldet.');

        return [
            'status' => 'success',
            'http_status' => 200,
            'message' => 'Sie wurden abgemeldet.',
        ];
    }

    public function isLockedOut(): bool
    {
        $until = Session::get(self::LOCKED_UNTIL);

        return is_int($until) && $until > time();
    }

    public function lockedForSeconds(): int
    {
        $until = Session::get(self::LOCKED_UNTIL);

        return is_int($until) ? max(0, $until - time()) : 0;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function findConfiguredSource(int $sourceId): ?array
    {
        foreach ($this->sources->configs(true) as $config) {
            if ((int) ($config['id'] ?? -1) === $sourceId && IdentitySourceService::isConfigured($config)) {
                return $config;
            }
        }

        return null;
    }

    /**
     * @param array<string,mixed> $config
     */
    private function checkPassword(array $config, string $username, string $password): bool
    {
        if ($this->verifyPassword !== null) {
            return (bool) ($this->verifyPassword)($config, $username, $password);
        }

        return (new LdapClient($config, app_logger()))->verifyUserPassword($username, $password);
    }

    private function clearUserSessionState(): void
    {
        $this->auth->clearSession();
        SmsCodeService::clearSession();
        Session::forget(KlinqController::SESSION_KEY);
        Session::forget(OfficeController::SESSION_KEY);
        Session::forget('_orvanta_alive');

        if (isset($_SESSION) && is_array($_SESSION)) {
            foreach (array_keys($_SESSION) as $key) {
                if (is_string($key) && str_starts_with($key, 'orvanta_')) {
                    Session::forget($key);
                }
            }
        }
    }

    private function clearAttempts(): void
    {
        Session::forget(self::ATTEMPTS_KEY);
        Session::forget(self::LOCKED_UNTIL);
    }

    private function registerFailedAttempt(): void
    {
        $attempts = Session::get(self::ATTEMPTS_KEY);
        $attempts = is_int($attempts) ? $attempts + 1 : 1;
        Session::put(self::ATTEMPTS_KEY, $attempts);

        if ($attempts >= self::MAX_ATTEMPTS) {
            Session::put(self::LOCKED_UNTIL, time() + self::LOCK_SECONDS);
            Session::put(self::ATTEMPTS_KEY, 0);
        }
    }
}
