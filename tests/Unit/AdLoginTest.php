<?php

declare(strict_types=1);

use App\Controllers\KlinqController;
use App\Controllers\OfficeController;
use App\Controllers\SsoController;
use App\Core\Request;
use App\Core\View;
use App\Repositories\AdminUserRepository;
use App\Repositories\IdentitySourceRepository;
use App\Repositories\PhonebookRepository;
use App\Repositories\SettingsRepository;
use App\Security\Auth;
use App\Security\Csrf;
use App\Security\SecretBox;
use App\Security\Session;
use App\Security\SsoAuth;
use App\Services\AdLoginService;
use App\Services\IdentitySourceService;
use App\Services\SettingsService;
use Tests\Support\Assert;
use Tests\Support\Runner;

function adLoginPdo(): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL)');
    $pdo->exec(
        "CREATE TABLE identity_sources (
            id INTEGER PRIMARY KEY AUTOINCREMENT, source_key TEXT NOT NULL, label TEXT NOT NULL, hosts TEXT NOT NULL DEFAULT '',
            port INTEGER NOT NULL DEFAULT 636, use_tls INTEGER NOT NULL DEFAULT 1, verify_cert INTEGER NOT NULL DEFAULT 1,
            timeout INTEGER NOT NULL DEFAULT 10, base_dn TEXT NOT NULL DEFAULT '', bind_dn TEXT NOT NULL DEFAULT '',
            bind_password TEXT NULL, user_filter TEXT NOT NULL DEFAULT '', group_base_dn TEXT NOT NULL DEFAULT '',
            group_filter TEXT NOT NULL DEFAULT '', group_name_attribute TEXT NOT NULL DEFAULT '', attributes TEXT NULL,
            sso_enabled INTEGER NOT NULL DEFAULT 0, sso_domain TEXT NOT NULL DEFAULT '', sso_dcs TEXT NULL, sso_ntp_servers TEXT NULL,
            sso_join_user TEXT NOT NULL DEFAULT '', sso_join_password TEXT NULL, sso_networks TEXT NULL, sso_hostnames TEXT NULL,
            sort_order INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"
    );
    $pdo->exec(
        'CREATE TABLE phonebook (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            external_id TEXT NULL,
            identity_source_id INTEGER NOT NULL DEFAULT 0,
            samaccount_name TEXT NULL,
            display_name TEXT NULL,
            first_name TEXT NULL,
            last_name TEXT NULL,
            title TEXT NULL,
            phone TEXT NULL,
            email TEXT NULL,
            department TEXT NULL,
            active INTEGER NOT NULL DEFAULT 1
        )'
    );
    $pdo->exec(
        'CREATE TABLE admin_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            role TEXT NOT NULL DEFAULT "admin",
            active INTEGER NOT NULL DEFAULT 1,
            last_login_at TEXT NULL
        )'
    );

    $set = $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (:k, :v)');
    foreach ([
        'ldap_label' => 'Zentrale',
        'ldap_host' => 'dc1.zentrale.local',
        'ldap_base_dn' => 'DC=zentrale,DC=local',
        'ldap_use_tls' => '1',
        'ldap_verify_cert' => '1',
    ] as $k => $v) {
        $set->execute(['k' => $k, 'v' => $v]);
    }

    $pdo->exec(
        "INSERT INTO identity_sources (id, source_key, label, hosts, base_dn, bind_dn, bind_password, sort_order, active) VALUES
         (1, 'HAMBURG', 'Standort Hamburg', 'dc1.hamburg.local', 'DC=hamburg,DC=local', 'CN=svc,DC=hamburg,DC=local', 'secret', 1, 1),
         (2, 'INAKTIV', 'Deaktiviert', 'dc1.inaktiv.local', 'DC=inaktiv,DC=local', '', NULL, 2, 0),
         (3, 'LEER', 'Unkonfiguriert', '', '', '', NULL, 3, 1)"
    );

    $insertUser = $pdo->prepare(
        'INSERT INTO phonebook (external_id, identity_source_id, samaccount_name, display_name, email, department, active)
         VALUES (:ext, :src, :sam, :name, :email, :dept, :active)'
    );
    $insertUser->execute([
        'ext' => 'z-1', 'src' => 0, 'sam' => 'erika.muster', 'name' => 'Erika Muster',
        'email' => 'erika@zentrale.local', 'dept' => 'Verwaltung', 'active' => 1,
    ]);
    $insertUser->execute([
        'ext' => 'h-1', 'src' => 1, 'sam' => 'max.nord', 'name' => 'Max Nord',
        'email' => 'max@hamburg.local', 'dept' => 'IT', 'active' => 1,
    ]);
    $insertUser->execute([
        'ext' => 'z-2', 'src' => 0, 'sam' => 'inaktiv.user', 'name' => 'Inaktiv',
        'email' => 'inaktiv@zentrale.local', 'dept' => 'IT', 'active' => 0,
    ]);

    return $pdo;
}

/**
 * @param array<string,mixed> $ssoConfig
 * @param (Closure(array<string,mixed>,string,string):bool)|null $verifier
 * @return array{service:AdLoginService,sso:SsoAuth,auth:Auth}
 */
function adLoginFixture(PDO $pdo, array $ssoConfig = [], ?Closure $verifier = null): array
{
    $settings = new SettingsService(new SettingsRepository($pdo), [
        'host' => '', 'port' => 636, 'use_tls' => true, 'verify_cert' => true, 'timeout' => 10,
        'base_dn' => '', 'bind_dn' => '', 'bind_password' => '', 'user_filter' => '',
        'group_base_dn' => '', 'group_filter' => '', 'group_name_attribute' => 'cn',
        'attributes' => ['external_id' => 'objectguid', 'samaccount_name' => 'samaccountname',
            'display_name' => 'displayname', 'first_name' => 'givenname', 'last_name' => 'sn',
            'title' => 'title', 'phone' => 'telephonenumber', 'email' => 'mail', 'department' => 'department'],
    ]);
    $sourceRepo = new IdentitySourceRepository($pdo);
    $sources = new IdentitySourceService($sourceRepo, $settings, new SecretBox(str_repeat('a', 32)));
    $sso = new SsoAuth(
        new PhonebookRepository($pdo),
        $ssoConfig + ['enabled' => false, 'auto_login' => true, 'header' => 'X-Remote-User', 'trusted_proxy' => '10.0.0.2'],
        null,
        $sourceRepo,
        'Zentrale'
    );
    $auth = new Auth(new AdminUserRepository($pdo), 3600);
    $service = new AdLoginService($sources, $sso, $auth, $verifier);

    return ['service' => $service, 'sso' => $sso, 'auth' => $auth];
}

Runner::test('AD-Anmeldung: availableSources liefert nur aktive, konfigurierte Quellen ohne Zugangsdaten', static function (): void {
    $_SESSION = [];
    $f = adLoginFixture(adLoginPdo());
    $sources = $f['service']->availableSources();

    Assert::same(2, count($sources));
    Assert::same(['id' => 0, 'key' => '', 'label' => 'Zentrale'], $sources[0]);
    Assert::same(['id' => 1, 'key' => 'HAMBURG', 'label' => 'Standort Hamburg'], $sources[1]);
});

Runner::test('AD-Anmeldung: Login gegen Zweitquelle, Passwort mit Leerzeichen, Session-Bereinigung und resolve bei deaktiviertem Windows-SSO', static function (): void {
    $_SESSION = [
        '_auth_user_id' => 7,
        '_auth_username' => 'admin',
        '_auth_role' => Auth::ROLE_ADMIN,
        '_auth_last_activity' => time(),
        KlinqController::SESSION_KEY => time(),
        OfficeController::SESSION_KEY => time(),
        'orvanta_delegate_mailboxes' => ['key' => 'old'],
        'orvanta_mailbox_address' => ['key' => 'old'],
        '_orvanta_alive' => time(),
        'orvanta_directory_quota' => ['key' => 'old'],
        'orvanta_sync_old' => time(),
        'sms_code' => ['hash' => 'x'],
        'sms_verified' => [1 => time()],
    ];
    $oldToken = Csrf::token();
    $captured = null;

    $f = adLoginFixture(adLoginPdo(), ['enabled' => false], static function (array $config, string $username, string $password) use (&$captured): bool {
        $captured = ['key' => $config['key'], 'username' => $username, 'password' => $password];

        return $username === 'max.nord' && $password === ' geheim 123 ';
    });

    $res = $f['service']->login(1, 'HAMBURG\\Max.Nord', ' geheim 123 ');
    Assert::same('success', $res['status']);
    Assert::same(200, $res['http_status']);
    Assert::same(['key' => 'HAMBURG', 'username' => 'max.nord', 'password' => ' geheim 123 '], $captured);

    // Manuelle AD-Anmeldung wirkt auch bei abgeschaltetem Windows-SSO.
    $resolved = $f['sso']->resolve(new Request('GET', '/'));
    Assert::true($resolved !== null, 'Manuelle AD-Anmeldung sollte aufgelöst werden');
    Assert::same('max.nord', $resolved['username']);
    Assert::same('HAMBURG', $resolved['source_key']);
    Assert::same('Standort Hamburg', $resolved['source_label']);

    // Vorherige benutzerbezogene Sitzungsdaten und Admin-Anmeldung wurden bereinigt, CSRF rotiert.
    Assert::false($f['auth']->check());
    Assert::null(Session::get(KlinqController::SESSION_KEY));
    Assert::null(Session::get(OfficeController::SESSION_KEY));
    Assert::null(Session::get('orvanta_delegate_mailboxes'));
    Assert::null(Session::get('orvanta_mailbox_address'));
    Assert::null(Session::get('_orvanta_alive'));
    Assert::null(Session::get('orvanta_directory_quota'));
    Assert::null(Session::get('orvanta_sync_old'));
    Assert::null(Session::get('sms_code'));
    Assert::null(Session::get('sms_verified'));
    Assert::true(Csrf::token() !== $oldToken, 'CSRF-Token sollte nach AD-Anmeldung rotieren');

    $_SESSION = [];
});

Runner::test('AD-Anmeldung: Fehlversuche sperren die Sitzung nach fünf Versuchen', static function (): void {
    $_SESSION = [];
    $f = adLoginFixture(adLoginPdo(), [], static fn (): bool => false);

    for ($i = 0; $i < 5; $i++) {
        $res = $f['service']->login(0, 'erika.muster', 'falsch');
        Assert::same('error', $res['status']);
        Assert::same(401, $res['http_status']);
    }

    Assert::true($f['service']->isLockedOut());
    $locked = $f['service']->login(0, 'erika.muster', 'falsch');
    Assert::same(429, $locked['http_status']);

    $_SESSION = [];
});

Runner::test('AD-Anmeldung: Validierung, fehlender Telefonbucheintrag, TLS-Fehler und Testmodus', static function (): void {
    $_SESSION = [];
    $pdo = adLoginPdo();

    // Ungueltige/deaktivierte Quelle und fehlende Eingaben
    $f = adLoginFixture($pdo, [], static fn (): bool => true);
    Assert::same(422, $f['service']->login(2, 'erika.muster', 'pw')['http_status']);
    Assert::same(422, $f['service']->login(3, 'erika.muster', 'pw')['http_status']);
    Assert::same(422, $f['service']->login(null, 'erika.muster', 'pw')['http_status']);
    Assert::same(422, $f['service']->login(0, '', 'pw')['http_status']);
    Assert::same(422, $f['service']->login(0, 'erika.muster', '')['http_status']);

    // Gueltige AD-Anmeldung, aber Konto fehlt oder ist inaktiv im Telefonbuch der Quelle
    Assert::same(403, $f['service']->login(0, 'unbekannt', 'pw')['http_status']);
    Assert::same(403, $f['service']->login(0, 'inaktiv.user', 'pw')['http_status']);
    Assert::same(403, $f['service']->login(1, 'erika.muster', 'pw')['http_status']);

    // Verzeichnis ohne TLS-Zertifikatspruefung -> 503 mit verstaendlichem Hinweis
    $tlsFail = adLoginFixture($pdo, [], static function (): bool {
        throw new RuntimeException('Passwortprüfung erfordert LDAP mit TLS und aktiver Zertifikatsprüfung.');
    });
    $tlsRes = $tlsFail['service']->login(0, 'erika.muster', 'pw');
    Assert::same(503, $tlsRes['http_status']);
    Assert::contains('LDAP-TLS', $tlsRes['message']);

    // Im SSO_FAKE_USER-Testmodus kein Wechsel und kein Abmelden
    $fake = adLoginFixture($pdo, ['fake_user' => 'erika.muster', 'fake_allowed' => true]);
    Assert::same(409, $fake['service']->login(0, 'erika.muster', 'pw')['http_status']);
    Assert::same(409, $fake['service']->logout()['http_status']);

    $_SESSION = [];
});

Runner::test('AD-Abmeldung: löscht Sitzung und verhindert sofortigen automatischen Windows-SSO-Rücksprung', static function (): void {
    $_SESSION = [
        KlinqController::SESSION_KEY => time(),
        'sms_verified' => [4 => time()],
    ];
    $oldToken = Csrf::token();
    $f = adLoginFixture(adLoginPdo(), ['enabled' => true, 'auto_login' => true], static fn (): bool => true);

    $f['service']->login(0, 'erika.muster', 'pw');
    Assert::true($f['sso']->resolve(new Request('GET', '/')) !== null, 'Sitzung sollte vor Abmeldung aktiv sein');

    $res = $f['service']->logout();
    Assert::same('success', $res['status']);
    Assert::same(200, $res['http_status']);
    Assert::null($f['sso']->resolve(new Request('GET', '/')));
    Assert::null(Session::get(KlinqController::SESSION_KEY));
    Assert::null(Session::get('sms_verified'));
    Assert::true(Csrf::token() !== $oldToken);

    // Nach Abmeldung darf $ssoAttempt nicht sofort wieder per Kerberos/NTLM anmelden.
    $htmlRequest = new Request('GET', '/', [], [], ['HTTP_ACCEPT' => 'text/html']);
    Assert::false($f['sso']->shouldAttempt($htmlRequest));

    $_SESSION = [];
});

Runner::test('SsoController: /api/sso/anmelden und /api/sso/abmelden verlangen gültiges CSRF-Token', static function (): void {
    $_SESSION = [];
    Csrf::token();
    $controller = new SsoController();

    $loginRes = $controller->adLogin(new Request('POST', '/api/sso/anmelden', [], [
        '_token' => 'ungueltig',
        'source_id' => '0',
        'username' => 'erika.muster',
        'password' => 'pw',
    ]));
    Assert::same(419, $loginRes->status());
    Assert::same('no-store', $loginRes->headers()['Cache-Control'] ?? '');

    $logoutRes = $controller->logout(new Request('POST', '/api/sso/abmelden', [], [
        '_token' => 'ungueltig',
    ]));
    Assert::same(419, $logoutRes->status());
    Assert::same('no-store', $logoutRes->headers()['Cache-Control'] ?? '');

    $_SESSION = [];
});

Runner::test('Basis-Layout: Fußzeilen-Link „Abmelden“ neben Administration/KAEP-Dashboard und AD-Anmeldedialog', static function (): void {
    $html = View::render('pages.sso_not_recognized', [
        'target' => '/',
        'appName' => 'Intranet',
        'themeCss' => '',
        'assetVersion' => '1',
        'kaepDashboardVisible' => true,
        'adLoginVisible' => true,
        'adLoginSources' => [
            ['id' => 0, 'key' => '', 'label' => 'Zentrale'],
            ['id' => 1, 'key' => 'HAMBURG', 'label' => 'Standort Hamburg'],
        ],
        'ssoUser' => [
            'username' => 'max.nord',
            'display_name' => 'Max Nord',
            'source_id' => 1,
            'source_label' => 'Standort Hamburg',
        ],
    ], 'layouts.base');

    Assert::contains('<a href="/admin">Administration</a>', $html);
    Assert::contains('<a href="/kaep-dashboard"', $html);
    Assert::contains('<a href="#abmelden" data-ad-login-open>Abmelden</a>', $html);
    Assert::contains('data-ad-login-overlay', $html);
    Assert::contains('<option value="0">Zentrale</option>', $html);
    Assert::contains('<option value="1" selected>Standort Hamburg</option>', $html);
    Assert::contains('data-ad-login-logout', $html);

    $hiddenHtml = View::render('pages.sso_not_recognized', [
        'target' => '/',
        'appName' => 'Intranet',
        'themeCss' => '',
        'assetVersion' => '1',
    ], 'layouts.base');
    Assert::false(str_contains($hiddenHtml, 'data-ad-login-open'));
});
