<?php

declare(strict_types=1);

use App\Support\Html;

/** @var string $content */
/** @var string $themeCss */
/** @var string $assetVersion */
/** @var string $appName */
$pageTitle = $pageTitle ?? ($siteTitle ?? $appName);
$activeNav = $activeNav ?? '';
$hasLogo = $hasLogo ?? false;
$headerLogoMode = $headerLogoMode ?? 'logo_text';
$hasCompleteLogo = $hasCompleteLogo ?? false;
$showCompleteLogo = $headerLogoMode === 'complete_svg' && $hasCompleteLogo;
$hasBackground = $hasBackground ?? false;
$siteSubtitleVisible = $siteSubtitleVisible ?? true;
$flashes = $flashes ?? [];
$announcements = $announcements ?? [];
$documentationEnabled = $documentationEnabled ?? false;
$csrfToken = $csrfToken ?? '';
$ssoUser = isset($ssoUser) && is_array($ssoUser) ? $ssoUser : null;
$ssoFake = !empty($ssoFake);
$adLoginVisible = !empty($adLoginVisible);
$adLoginSources = isset($adLoginSources) && is_array($adLoginSources) ? $adLoginSources : [];
$nonce = (string) ($GLOBALS['csp_nonce'] ?? '');
$metaRefresh = isset($metaRefresh) && is_string($metaRefresh) ? $metaRefresh : '';
$ssoLoginUrl = isset($ssoLoginUrl) && is_string($ssoLoginUrl) ? $ssoLoginUrl : '';
?>
<!doctype html>
<html lang="de" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <?php if ($metaRefresh !== '') { ?>
        <meta http-equiv="refresh" content="0;url=<?= Html::e($metaRefresh) ?>">
    <?php } ?>
    <meta name="csrf-token" content="<?= Html::e($csrfToken) ?>">
    <title><?= Html::e($pageTitle) ?> – <?= Html::e($siteTitle ?? $appName) ?></title>
    <link rel="icon" href="/assets/images/favicon.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/app.css?v=<?= Html::e($assetVersion) ?>">
    <style nonce="<?= Html::e($nonce) ?>"><?= $themeCss ?><?php if ($hasBackground) { ?>:root{--watermark-image:url('/hintergrundbild');}<?php } ?></style>
</head>
<body data-page="<?= Html::e($activeNav) ?>">
<a class="skip-link" href="#inhalt">Zum Inhalt springen</a>

<?php if ($hasBackground) { ?>
    <div class="site-watermark" aria-hidden="true"></div>
<?php } ?>

<?php ob_start(); ?>
            <?php if ($announcements !== [] || !empty($orvantaReminders)) { ?>
                <details class="site-nav__dropdown" data-announcement-menu<?= !empty($orvantaReminders) ? ' data-orvanta-reminders' : '' ?><?= $announcements === [] ? ' hidden' : '' ?>>
                    <summary class="site-nav__link site-nav__summary">
                        <span class="site-nav__summary-label">Mitteilungen</span>
                        <span class="site-nav__summary-count" aria-hidden="true"><?= count($announcements) ?></span>
                        <span class="site-nav__chevron" aria-hidden="true"></span>
                    </summary>
                    <ul class="site-nav__dropdown-list">
                        <?php if (!empty($orvantaReminders)) { ?><li class="site-nav__dropdown-reminders" data-orvanta-reminder-list hidden></li><?php } ?>
                        <?php foreach ($announcements as $announcementItem) {
                            $announcementItemId = (int) $announcementItem['id']; ?>
                            <li>
                                <button type="button"
                                        class="site-nav__dropdown-item"
                                        data-announcement-open
                                        data-announcement-id="<?= $announcementItemId ?>">
                                    <?= Html::e((string) $announcementItem['title']) ?>
                                </button>
                            </li>
                        <?php } ?>
                    </ul>
                </details>
            <?php } ?>
<?php $announcementMenu = (string) ob_get_clean(); ?>
<?php ob_start(); ?>
            <?php if ($ssoUser !== null) {
                $ssoName = trim((string) ($ssoUser['display_name'] ?? '')) ?: (string) ($ssoUser['username'] ?? '');
                $ssoInitials = '';
                foreach (preg_split('/[\s._-]+/u', $ssoName, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ssoPart) {
                    if (mb_strlen($ssoInitials) < 2) {
                        $ssoInitials .= mb_strtoupper(mb_substr($ssoPart, 0, 1));
                    }
                }
                $ssoTitle = 'Angemeldet als ' . $ssoName . ' (' . (string) ($ssoUser['username'] ?? '') . ')'
                    . (!empty($ssoUser['fake']) ? ' – simulierte Anmeldung (Testmodus)' : '');
                ?>
                <span class="site-user<?= !empty($ssoUser['fake']) ? ' site-user--fake' : '' ?>" title="<?= Html::e($ssoTitle) ?>" data-sso-user>
                    <span class="site-user__avatar" aria-hidden="true"><?= Html::e($ssoInitials) ?></span>
                    <span class="visually-hidden">Angemeldet als</span>
                    <span class="site-user__name"><?= Html::e($ssoName) ?></span>
                    <?php if (!empty($ssoUser['fake'])) { ?>
                        <span class="site-user__badge">Test</span>
                    <?php } ?>
                </span>
            <?php } elseif ($ssoLoginUrl !== '') { ?>
                <a class="site-nav__link site-nav__link--sso" href="<?= Html::e($ssoLoginUrl) ?>" title="Mit dem Windows-Konto anmelden, um persönliche Inhalte zu sehen">Mit Windows anmelden</a>
            <?php } ?>
<?php $ssoBlock = trim((string) ob_get_clean()); ?>
<header class="site-header<?= $showCompleteLogo ? ' site-header--complete' : '' ?>">
    <div class="site-header__inner<?= !empty($emergencyPlanVisible) ? ' site-header__inner--emergency' : '' ?>">
        <a class="brand" href="/">
            <?php if ($showCompleteLogo) { ?>
                <img class="brand__logo brand__logo--complete" src="/logo-komplett" alt="<?= Html::e($siteTitle ?? $appName) ?>">
            <?php } else { ?>
                <?php if ($hasLogo) { ?>
                    <img class="brand__logo" src="/logo" alt="<?= Html::e($siteTitle ?? $appName) ?>">
                <?php } else { ?>
                    <span class="brand__mark" aria-hidden="true"><?= Html::e(mb_substr((string) ($siteTitle ?? $appName), 0, 2)) ?></span>
                <?php } ?>
                <span class="brand__text">
                    <span class="brand__title"><?= Html::e($siteTitle ?? $appName) ?></span>
                    <?php if (($siteSubtitleVisible ?? true) && ($siteSubtitle ?? '') !== '') { ?>
                        <span class="brand__subtitle"><?= Html::e($siteSubtitle) ?></span>
                    <?php } ?>
                </span>
            <?php } ?>
        </a>

        <?php if (!empty($emergencyPlanVisible)) { ?>
            <div class="site-header__center">
                <?php if ($announcementMenu !== '') { ?><div class="site-header__desktop-only"><?= $announcementMenu ?></div><?php } ?>
                <a class="button emergency-plan-button" href="/notfallplan">Notfallplan</a>
            </div>
        <?php } ?>
        <div class="site-header__mobile">
            <?php if ($ssoBlock !== '') { ?><span class="site-header__mobile-user"><?= $ssoBlock ?></span><?php } ?>
            <button type="button" class="site-nav-toggle" data-nav-toggle aria-controls="site-nav" aria-expanded="false">
                <span class="site-nav-toggle__icon" aria-hidden="true"></span>
                <span class="visually-hidden">Menü</span>
            </button>
        </div>
        <nav class="site-nav" id="site-nav" aria-label="Hauptnavigation" data-site-nav>
            <?php if (!empty($emergencyPlanVisible) && $announcementMenu !== '') { ?><div class="site-nav__mobile-only"><?= $announcementMenu ?></div><?php } ?>
            <?php if (empty($emergencyPlanVisible)) { echo $announcementMenu; } ?>
            <a class="site-nav__link<?= $activeNav === 'home' ? ' is-active' : '' ?>" href="/"<?= $activeNav === 'home' ? ' aria-current="page"' : '' ?>>Start</a>
            <a class="site-nav__link<?= $activeNav === 'phonebook' ? ' is-active' : '' ?>" href="/telefonliste"<?= $activeNav === 'phonebook' ? ' aria-current="page"' : '' ?>>Telefonliste</a>
            <span class="site-nav__desktop-only"><?= $ssoBlock ?></span>
            <button type="button" class="theme-toggle" data-theme-toggle aria-live="polite">
                <span class="theme-toggle__icon" aria-hidden="true"></span>
                <span class="theme-toggle__label">Design wechseln</span>
            </button>
        </nav>
    </div>
</header>

<main id="inhalt" class="container main">
    <?php require __DIR__ . '/../partials/flash.php'; ?>
    <?= $content ?>
</main>

<footer class="site-footer">
    <div class="container site-footer__inner">
        <span><?= Html::e(($footerText ?? '') !== '' ? $footerText : ($siteTitle ?? $appName)) ?></span>
        <nav class="site-footer__links" aria-label="Fußnavigation">
            <?php if ($documentationEnabled) { ?>
                <a href="/manuals/anwenderhandbuch.pdf" target="_blank" rel="noopener">Anwenderhandbuch</a>
            <?php } ?>
            <a href="/admin">Administration</a>
            <?php if (!empty($kaepDashboardVisible)) { ?>
                <a href="/kaep-dashboard" target="_blank" rel="noopener">KAEP-Dashboard</a>
            <?php } ?>
            <?php if ($adLoginVisible) { ?>
                <a href="#abmelden" data-ad-login-open>Abmelden</a>
            <?php } ?>
        </nav>
    </div>
</footer>

<?php if ($announcements !== []) { ?>
    <?php foreach ($announcements as $announcementItem) {
        $announcementItemId = (int) $announcementItem['id'];
        $announcementItemVersion = (string) ($announcementItem['updated_at'] ?? $announcementItem['created_at'] ?? '');
        ?>
        <template class="announcement-template"
                  data-announcement-id="<?= $announcementItemId ?>"
                  data-announcement-version="<?= Html::e($announcementItemVersion) ?>">
            <h2 class="announcement-overlay__title"><?= Html::e((string) $announcementItem['title']) ?></h2>
            <p class="announcement-overlay__text"><?= nl2br(Html::e((string) $announcementItem['message'])) ?></p>
        </template>
    <?php } ?>
    <div class="announcement-overlay"
         data-announcement-overlay
         role="dialog"
         aria-modal="true"
         aria-labelledby="announcement-overlay-title"
         hidden>
        <div class="announcement-overlay__box">
            <div data-announcement-content></div>
            <div class="announcement-overlay__actions">
                <button type="button" class="button button--primary" data-announcement-dismiss>Verstanden</button>
            </div>
        </div>
    </div>
<?php } ?>

<div class="announcement-overlay"
     data-alarm-overlay
     role="dialog"
     aria-modal="true"
     aria-labelledby="alarm-overlay-title"
     hidden>
    <div class="announcement-overlay__box">
        <h2 class="announcement-overlay__title" id="alarm-overlay-title">Alarmierung auslösen</h2>
        <p class="announcement-overlay__text" data-alarm-details></p>

        <div class="alarm-freetext">
            <label class="alarm-freetext__toggle">
                <input type="checkbox" data-alarm-freetext-toggle>
                Freitext hinzufügen
            </label>
            <div class="alarm-freetext__body" data-alarm-freetext-body hidden>
                <textarea class="alarm-freetext__input" data-alarm-freetext rows="3" maxlength="255"
                          placeholder="Zusätzlicher Text für die Meldung …"></textarea>
                <p class="alarm-freetext__counter" data-alarm-freetext-counter aria-live="polite"></p>
            </div>
        </div>

        <div class="alarm-preview">
            <p class="alarm-preview__label">Vorschau</p>
            <div class="alarm-preview__phone" aria-hidden="true">
                <div class="alarm-preview__screen">
                    <div class="alarm-preview__message" data-alarm-preview-message></div>
                </div>
            </div>
        </div>

        <div class="announcement-overlay__actions">
            <button type="button" class="button button--ghost" data-alarm-cancel>Abbrechen</button>
            <button type="button" class="button button--danger" data-alarm-confirm>Alarmierung auslösen</button>
        </div>
    </div>
</div>

<div class="announcement-overlay"
     data-sms-overlay
     role="dialog"
     aria-modal="true"
     aria-labelledby="sms-overlay-title"
     hidden>
    <div class="announcement-overlay__box sms-overlay__box">
        <h2 class="announcement-overlay__title" id="sms-overlay-title">Geschützter Zugriff</h2>
        <p class="announcement-overlay__text" data-sms-title></p>

        <form class="sms-overlay__form" data-sms-stage="phone" novalidate>
            <div class="field">
                <label for="sms-phone">Rufnummer</label>
                <input type="tel" id="sms-phone" name="phone" inputmode="tel" autocomplete="tel"
                       placeholder="+49 170 1234567" maxlength="64">
                <p class="field__hint field__hint--error" data-sms-error hidden></p>
            </div>
            <div class="announcement-overlay__actions">
                <button type="button" class="button button--ghost" data-sms-cancel>Abbrechen</button>
                <button type="submit" class="button button--primary" data-sms-request>Code anfordern</button>
            </div>
        </form>

        <form class="sms-overlay__form" data-sms-stage="code" hidden novalidate>
            <p class="sms-overlay__countdown">Code gültig für <strong data-sms-countdown>120</strong> Sekunden.</p>
            <div class="field">
                <label for="sms-code">Sechsstelliger Code</label>
                <input type="text" id="sms-code" name="code" inputmode="numeric" autocomplete="one-time-code"
                       maxlength="6" pattern="[0-9]{6}" placeholder="123456">
                <p class="field__hint field__hint--error" data-sms-error hidden></p>
            </div>
            <div class="announcement-overlay__actions">
                <button type="button" class="button button--ghost" data-sms-back>Zurück</button>
                <button type="submit" class="button button--primary" data-sms-verify>Bestätigen</button>
            </div>
        </form>
    </div>
</div>

<?php if ($adLoginVisible) {
    $adCurrentName = $ssoUser !== null
        ? (trim((string) ($ssoUser['display_name'] ?? '')) ?: (string) ($ssoUser['username'] ?? ''))
        : '';
    $adCurrentSource = $ssoUser !== null ? trim((string) ($ssoUser['source_label'] ?? '')) : '';
    ?>
    <div class="announcement-overlay"
         data-ad-login-overlay
         role="dialog"
         aria-modal="true"
         aria-labelledby="ad-login-overlay-title"
         hidden>
        <div class="announcement-overlay__box ad-login-overlay__box">
            <h2 class="announcement-overlay__title" id="ad-login-overlay-title">Mit AD-Konto anmelden</h2>
            <?php if ($adCurrentName !== '') { ?>
                <p class="announcement-overlay__text">
                    Aktuell angemeldet: <strong><?= Html::e($adCurrentName) ?></strong><?php if ($adCurrentSource !== '') { ?> (<?= Html::e($adCurrentSource) ?>)<?php } ?>.
                </p>
            <?php } else { ?>
                <p class="announcement-overlay__text">
                    Melden Sie sich mit Ihren Active-Directory-Zugangsdaten an.
                </p>
            <?php } ?>

            <?php if ($ssoFake) { ?>
                <p class="field__hint field__hint--error ad-login-overlay__notice">Im Testmodus (SSO_FAKE_USER) ist kein Benutzerwechsel möglich.</p>
                <div class="announcement-overlay__actions ad-login-overlay__actions">
                    <button type="button" class="button button--ghost" data-ad-login-cancel>Schließen</button>
                </div>
            <?php } elseif ($adLoginSources === []) { ?>
                <p class="field__hint field__hint--error ad-login-overlay__notice">Es ist derzeit keine aktive Identitätsquelle konfiguriert.</p>
                <p class="field__hint field__hint--error ad-login-overlay__error" data-ad-login-error hidden role="alert"></p>
                <div class="announcement-overlay__actions ad-login-overlay__actions">
                    <?php if ($ssoUser !== null) { ?>
                        <button type="button" class="button button--danger ad-login-overlay__logout" data-ad-login-logout>Abmelden</button>
                    <?php } ?>
                    <button type="button" class="button button--ghost" data-ad-login-cancel>Schließen</button>
                </div>
            <?php } else { ?>
                <form class="ad-login-overlay__form" data-ad-login-form novalidate>
                    <div class="field">
                        <label for="ad-login-source">Identitätsquelle</label>
                        <select id="ad-login-source" name="source_id">
                            <?php foreach ($adLoginSources as $adSource) {
                                $selected = $ssoUser !== null && (int) ($ssoUser['source_id'] ?? -1) === (int) $adSource['id'];
                                ?>
                                <option value="<?= (int) $adSource['id'] ?>"<?= $selected ? ' selected' : '' ?>><?= Html::e((string) $adSource['label']) ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="ad-login-username">Benutzername</label>
                        <input type="text" id="ad-login-username" name="username" autocomplete="username" maxlength="128" placeholder="z. B. m.mustermann" required>
                    </div>
                    <div class="field">
                        <label for="ad-login-password">Passwort</label>
                        <input type="password" id="ad-login-password" name="password" autocomplete="current-password" maxlength="256" required>
                    </div>
                    <p class="field__hint field__hint--error ad-login-overlay__error" data-ad-login-error hidden role="alert"></p>
                    <div class="announcement-overlay__actions ad-login-overlay__actions">
                        <?php if ($ssoUser !== null) { ?>
                            <button type="button" class="button button--ghost ad-login-overlay__logout" data-ad-login-logout>Nur abmelden</button>
                        <?php } ?>
                        <button type="button" class="button button--ghost" data-ad-login-cancel>Abbrechen</button>
                        <button type="submit" class="button button--primary" data-ad-login-submit>Anmelden</button>
                    </div>
                </form>
            <?php } ?>
        </div>
    </div>
<?php } ?>

<script src="/assets/js/app.js?v=<?= Html::e($assetVersion) ?>" defer></script>
<?php if (!empty($orvantaReminders)) { ?>
    <script src="/assets/js/orvanta-reminders.js?v=<?= Html::e($assetVersion) ?>" data-csrf="<?= Html::e($csrfToken) ?>" defer></script>
<?php } ?>
<?php if (($pageScript ?? '') !== '') { ?>
    <script src="/assets/js/<?= Html::e($pageScript) ?>?v=<?= Html::e($assetVersion) ?>" defer></script>
<?php } ?>
</body>
</html>
