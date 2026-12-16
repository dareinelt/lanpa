<?php

declare(strict_types=1);

namespace Tests\Unit;

use Tests\Support\TestCase;

/**
 * In der Intranet-Integration (LANPA) erfolgt der Benutzerwechsel ueber den
 * Fusszeilen-Link der Intranet-Startseite; die wirkungslose Abmelden-Schaltflaeche
 * in KLINQ ist daher aus dem Layout entfernt.
 */
final class AppLayoutLogoutRemovedTest extends TestCase
{
    public function testSidebarHasNoLogoutButton(): void
    {
        $layout = file_get_contents(dirname(__DIR__, 2) . '/resources/views/partials/app_layout.php');
        $this->assertTrue(is_string($layout) && $layout !== '', 'app_layout.php konnte nicht gelesen werden');
        $this->assertFalse(str_contains($layout, 'action="/logout"'), 'KLINQ-Layout darf kein Abmelde-Formular mehr enthalten');
        $this->assertFalse(str_contains($layout, 'sidebar-footer'), 'KLINQ-Layout darf keinen sidebar-footer mehr enthalten');
        $this->assertFalse(str_contains($layout, 'Abmelden'), 'KLINQ-Layout darf keinen Abmelden-Button mehr enthalten');
    }
}
