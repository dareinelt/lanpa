<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Container;
use App\Core\Request;
use App\Core\Response;
use App\Security\Csrf;
use App\Security\Session;
use App\Security\SsoAuth;

/**
 * Freiwillige Windows-Anmeldung (Kerberos/NTLM) sowie manuelle AD-Anmeldung
 * und Abmeldung ueber das Anmeldefenster der Startseite. Die Seite ist ohne
 * Anmeldung nutzbar; nur /sso/anmelden verlangt im auth-Container die Anmeldung.
 *
 *   /sso?ziel=…        merkt sich das Ziel (ohne Anmeldung) und leitet weiter
 *   /sso/anmelden      Anmeldung im auth-Container; uebernimmt den erkannten Benutzer
 *   /sso/nicht-erkannt Fehlerseite (401) des auth-Containers fuer Browser ohne
 *                      Domaenenanmeldung: sofort zurueck zum Ziel
 *   /api/sso/anmelden  Manuelle Anmeldung mit AD-Zugangsdaten einer Identitaetsquelle
 *   /api/sso/abmelden  Beendet die aktuelle Intranet-Anmeldung
 */
final class SsoController extends Controller
{
    public function start(Request $request): Response
    {
        $target = SsoAuth::safeTarget($request->query('ziel'));
        $sso = Container::sso();
        if (!$sso->isEnabled() || $sso->isFake()) {
            return $this->redirect($target);
        }

        Session::put(SsoAuth::RETURN_KEY, $target);
        Session::put(SsoAuth::ATTEMPT_KEY, time());

        return $this->noStore(Response::redirect('/sso/anmelden'));
    }

    public function login(Request $request): Response
    {
        $target = $this->takeTarget();
        $sso = Container::sso();
        $user = $sso->resolveHeader($request);

        if ($user !== null) {
            $sso->remember($user);
        } elseif ($sso->isTrusted($request) && trim((string) ($request->server['HTTP_X_REMOTE_USER'] ?? '')) !== '') {
            app_logger()->info('Windows-Anmeldung ohne passenden Telefonbucheintrag.', [
                'source' => (string) ($request->server['HTTP_X_REMOTE_SOURCE'] ?? ''),
            ]);
        }

        return $this->noStore(Response::redirect($target));
    }

    /**
     * Manuelle Anmeldung mit AD-Benutzername und Passwort gegen eine gewaehlte
     * aktive Identitaetsquelle.
     */
    public function adLogin(Request $request): Response
    {
        if (!Csrf::isValid($request->input('_token'))) {
            return Response::json([
                'status' => 'error',
                'message' => 'Die Sitzung ist abgelaufen. Bitte Seite neu laden.',
            ], 419);
        }

        $rawSourceId = $request->input('source_id');
        $sourceId = $rawSourceId !== null && preg_match('/^\d+$/', $rawSourceId) === 1
            ? (int) $rawSourceId
            : null;
        $username = (string) ($request->input('username', '') ?? '');
        // Passwort bewusst nicht trimmen (Leerzeichen koennen Teil eines AD-Passworts sein).
        $password = isset($request->post['password']) && is_string($request->post['password'])
            ? $request->post['password']
            : '';

        $result = Container::adLogin()->login($sourceId, $username, $password);
        if ($result['status'] === 'success') {
            $this->expireKlinqCookie($request);
        }

        $payload = [
            'status' => $result['status'],
            'message' => $result['message'],
        ];
        if (isset($result['user']) && is_array($result['user'])) {
            $payload['user'] = [
                'username' => (string) ($result['user']['username'] ?? ''),
                'display_name' => (string) ($result['user']['display_name'] ?? ''),
                'source_label' => (string) ($result['user']['source_label'] ?? ''),
            ];
        }

        return Response::json($payload, $result['http_status']);
    }

    /**
     * Meldet die aktuelle Intranet-Sitzung ab und invalidiert das KLINQ-Cookie.
     */
    public function logout(Request $request): Response
    {
        if (!Csrf::isValid($request->input('_token'))) {
            return Response::json([
                'status' => 'error',
                'message' => 'Die Sitzung ist abgelaufen. Bitte Seite neu laden.',
            ], 419);
        }

        $result = Container::adLogin()->logout();
        if ($result['status'] === 'success') {
            $this->expireKlinqCookie($request);
        }

        return Response::json([
            'status' => $result['status'],
            'message' => $result['message'],
        ], $result['http_status']);
    }

    /**
     * Status 401 bleibt erhalten, damit Domaenen-Clients die Aufforderung des
     * auth-Containers (WWW-Authenticate) weiterhin beantworten. Der auth-
     * Container liefert diese Seite auch waehrend eines noch laufenden
     * Handshakes (jede 401-Antwort); das Ziel bleibt daher gespeichert, bis
     * /sso/anmelden es uebernimmt.
     */
    public function notRecognized(Request $request): Response
    {
        $target = SsoAuth::safeTarget((string) Session::get(SsoAuth::RETURN_KEY, '/'));

        return $this->noStore($this->view('pages.sso_not_recognized', [
            'pageTitle' => 'Ohne Windows-Anmeldung',
            'target' => $target,
            'metaRefresh' => $target,
        ], 'layouts.base', 401));
    }

    private function takeTarget(): string
    {
        $target = SsoAuth::safeTarget((string) Session::get(SsoAuth::RETURN_KEY, '/'));
        Session::forget(SsoAuth::RETURN_KEY);

        return $target;
    }

    private function noStore(Response $response): Response
    {
        return $response->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Entfernt das KLINQ-Sitzungscookie (Path=/), damit bereits geoeffnete
     * KLINQ-Tabs nach Abmeldung oder Benutzerwechsel sofort die neue Identitaet
     * ueber /klinq-starten beziehen.
     */
    private function expireKlinqCookie(Request $request): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }

        $secure = $request->isSecure() || (bool) Config::get('app.force_secure_cookies', false);
        setcookie('ASSETSESSID', '', [
            'expires' => time() - 42000,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
