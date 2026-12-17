<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Config;
use App\Core\Env;
use App\Security\CurrentUser;
use App\Security\Permissions;
use App\Exceptions\ForbiddenException;
use Tests\Support\TestCase;

final class PermissionsTest extends TestCase
{
    private Permissions $permissions;

    protected function setUp(): void
    {
        $this->permissions = new Permissions(new Config(dirname(__DIR__, 2) . '/config'));
    }

    public function testAdminHasEverything(): void
    {
        $this->assertTrue($this->permissions->roleHas('admin', 'settings.manage'));
        $this->assertTrue($this->permissions->roleHas('admin', 'assets.manage'));
    }

    public function testReadonlyHasNoAssetPermissions(): void
    {
        $this->assertSame(
            ['portal.view', 'portal.create', 'knowledgebase.view'],
            $this->permissions->forRole('readonly'),
            'Die Rolle "readonly" („Nur lesen“) darf ausschließlich den eigenen Help-Desk-Bereich öffnen'
        );
        $this->assertFalse($this->permissions->roleHas('readonly', 'assets.view'));
        $this->assertFalse($this->permissions->roleHas('readonly', 'dashboard.view'));
        $this->assertFalse($this->permissions->roleHas('readonly', 'assets.manage'));
        $this->assertFalse($this->permissions->roleHas('readonly', 'audit.view'), 'Audit-Log enthält Benutzer-/IP-Daten');
    }

    public function testRolesWithAssetAccessKeepReadOnlyAssetPermissions(): void
    {
        foreach (['assetmanagement', 'lager', 'einkauf', 'helpdesk_agent', 'helpdesk_lead', 'helpdesk_admin'] as $role) {
            $this->assertTrue($this->permissions->roleHas($role, 'assets.view'), "{$role} braucht lesenden Assetzugriff");
            $this->assertTrue($this->permissions->roleHas($role, 'dashboard.view'), "{$role} braucht das Dashboard");
        }
        $this->assertFalse($this->permissions->roleHas('lager', 'audit.view'));
        $this->assertTrue($this->permissions->roleHas('assetmanagement', 'audit.view'));
    }

    public function testPortalRoleHasNoAssetPermissions(): void
    {
        $this->assertTrue($this->permissions->roleExists('portal'));
        $this->assertSame(
            ['portal.view', 'portal.create', 'knowledgebase.view'],
            $this->permissions->forRole('portal'),
            'Die Rolle "portal" darf ausschließlich den eigenen Help-Desk-Bereich öffnen'
        );
        $this->assertFalse($this->permissions->roleHas('portal', 'dashboard.view'));
        $this->assertFalse($this->permissions->roleHas('portal', 'assets.view'));
        $this->assertFalse($this->permissions->roleHas('portal', 'helpdesk.view'));
    }

    /**
     * Der Aufgabenbereich gehört den Help-Desk-Rollen. Nicht-Agenten sehen dort nichts – auch
     * dann nicht, wenn sie die Berechtigungsgruppe „Aufgabenverteilung“ erhalten haben: die
     * Gruppe ergänzt nur das Zuweisen innerhalb des Bereichs.
     */
    public function testTaskPermissionsStayWithHelpdeskRoles(): void
    {
        foreach (['portal', 'readonly', 'assetmanagement', 'lager', 'einkauf'] as $role) {
            $this->assertFalse($this->permissions->roleHas($role, 'helpdesk.tasks'), $role . ' darf den Aufgabenbereich nicht öffnen');
            $this->assertFalse($this->permissions->roleHas($role, 'helpdesk.tasks.assign'), $role . ' weist keine Aufgaben zu');
            $this->assertFalse($this->permissions->roleHas($role, 'helpdesk.view'), $role . ' gehört nicht zum Agentenbereich');
        }

        foreach (['helpdesk_agent', 'helpdesk_lead', 'helpdesk_admin', 'admin'] as $role) {
            $this->assertTrue($this->permissions->roleHas($role, 'helpdesk.tasks'), $role . ' bearbeitet Aufgaben');
        }

        foreach (['statistik', 'ticketaufruf', 'ticket_loeschen', 'ticket_stornieren', 'vorlagen'] as $group) {
            $this->assertFalse($this->permissions->groupHas($group, 'helpdesk.tasks'), 'Gruppe ' . $group . ' öffnet den Aufgabenbereich nicht');
        }
        $this->assertTrue($this->permissions->groupHas('aufgabenverteilung', 'helpdesk.tasks.assign'));
        $this->assertFalse($this->permissions->groupHas('aufgabenverteilung', 'helpdesk.tasks'), 'Die Gruppe weist zu, sie öffnet den Bereich nicht');
        $this->assertFalse($this->permissions->hasEffective('portal', ['aufgabenverteilung'], 'helpdesk.tasks'));
        $this->assertFalse($this->permissions->hasEffective('lager', ['aufgabenverteilung'], 'helpdesk.tasks'));
    }

    public function testTemplateGroupOnlyOpensTemplateManagement(): void
    {
        $this->assertTrue($this->permissions->groupExists('vorlagen'));
        $this->assertTrue($this->permissions->groupHas('vorlagen', 'helpdesk.templates'));
        $this->assertFalse($this->permissions->groupHas('vorlagen', 'helpdesk.templates.manage'), 'Nur Leitung und Administration verwalten alle Vorlagen');
        $this->assertFalse($this->permissions->groupHas('vorlagen', 'helpdesk.view'), 'Die Gruppe öffnet keinen Agentenbereich');
        $this->assertFalse($this->permissions->groupHas('vorlagen', 'helpdesk.admin'));
        $this->assertFalse($this->permissions->groupHas('vorlagen', 'helpdesk.categories'));

        $this->assertTrue($this->permissions->hasEffective('portal', ['vorlagen'], 'helpdesk.templates'));
        $this->assertFalse($this->permissions->hasEffective('portal', ['vorlagen'], 'helpdesk.categories'), 'Der Reiter „Vorlagen“ bleibt der einzige');

        foreach (['helpdesk_lead', 'helpdesk_admin', 'admin'] as $role) {
            $this->assertTrue($this->permissions->roleHas($role, 'helpdesk.templates.manage'), $role . ' verwaltet alle Vorlagen');
        }
        $this->assertFalse($this->permissions->roleHas('helpdesk_agent', 'helpdesk.templates.manage'));
    }

    public function testAssetmanagementGroupGrantsMasterDataNextToAgentRole(): void
    {
        $this->assertTrue($this->permissions->groupExists('assetmanagement'));
        foreach (['locations.manage', 'manufacturers.manage', 'articles.manage', 'assets.manage'] as $permission) {
            $this->assertFalse($this->permissions->hasEffective('helpdesk_agent', [], $permission), 'Agent ohne Gruppe: ' . $permission);
            $this->assertTrue($this->permissions->hasEffective('helpdesk_agent', ['assetmanagement'], $permission), 'Agent mit Gruppe: ' . $permission);
            $this->assertTrue($this->permissions->hasEffective('helpdesk_lead', ['assetmanagement'], $permission), 'Leitung mit Gruppe: ' . $permission);
        }
        $this->assertSame($this->permissions->forRole('assetmanagement'), $this->permissions->forGroup('assetmanagement'));
        $this->assertFalse($this->permissions->groupHas('assetmanagement', 'helpdesk.view'), 'Die Gruppe öffnet den Agentenbereich nicht');
        $this->assertFalse($this->permissions->groupHas('assetmanagement', 'settings.manage'));
    }

    public function testLagerCanCheckoutButNotManageSettings(): void    {
        $this->assertTrue($this->permissions->roleHas('lager', 'movements.checkout'));
        $this->assertFalse($this->permissions->roleHas('lager', 'settings.manage'));
    }

    public function testEinkaufManagesOrdersOnly(): void
    {
        $this->assertTrue($this->permissions->roleHas('einkauf', 'orders.manage'));
        $this->assertFalse($this->permissions->roleHas('einkauf', 'movements.checkout'));
    }

    public function testUnknownRoleHasNoPermissions(): void
    {
        $this->assertSame([], $this->permissions->forRole('does-not-exist'));
        $this->assertFalse($this->permissions->roleExists('does-not-exist'));
    }

    public function testCurrentUserRequireThrowsForbidden(): void
    {
        $user = new CurrentUser($this->permissions);
        $this->assertFalse($user->isAuthenticated());
        $user->login(['id' => 1, 'username' => 'ro', 'display_name' => 'RO', 'role' => 'readonly']);
        $this->assertTrue($user->can('portal.view'));
        $this->assertFalse($user->can('assets.view'));
        $this->assertThrows(ForbiddenException::class, static fn () => $user->require('assets.view'));
        $this->assertThrows(ForbiddenException::class, static fn () => $user->require('assets.manage'));
        $user->logout();
        $this->assertFalse($user->isAuthenticated());
    }

    // ------------------------------------------------------------------ Berechtigungsgruppen

    public function testGroupGrantsPermissionInAdditionToRole(): void
    {
        $this->assertTrue($this->permissions->groupExists('statistik'));
        $this->assertTrue($this->permissions->groupHas('statistik', 'helpdesk.reports'));
        $this->assertFalse($this->permissions->roleHas('helpdesk_agent', 'helpdesk.reports'), 'Ticket-Berichte werden nur über die Gruppe „Statistik“ vergeben');

        $this->assertFalse($this->permissions->hasEffective('helpdesk_agent', [], 'helpdesk.reports'));
        $this->assertTrue($this->permissions->hasEffective('helpdesk_agent', ['statistik'], 'helpdesk.reports'));
        // Admins haben das Recht bereits über die Rolle, unabhängig von Gruppen.
        $this->assertTrue($this->permissions->hasEffective('admin', [], 'helpdesk.reports'));
    }

    public function testCurrentUserCanCombinesRoleAndGroups(): void
    {
        $user = new CurrentUser($this->permissions);
        $user->login(['id' => 2, 'username' => 'agent', 'display_name' => 'Agent', 'role' => 'helpdesk_agent']);
        $this->assertFalse($user->can('helpdesk.reports'));

        $user->login(['id' => 2, 'username' => 'agent', 'display_name' => 'Agent', 'role' => 'helpdesk_agent', 'groups' => ['statistik']]);
        $this->assertTrue($user->can('helpdesk.reports'));
        $this->assertSame(['statistik'], $user->groups());
    }

    public function testDeleteAndCancelRequireDedicatedGroups(): void
    {
        $this->assertTrue($this->permissions->groupExists('ticket_loeschen'));
        $this->assertTrue($this->permissions->groupExists('ticket_stornieren'));
        $this->assertTrue($this->permissions->groupHas('ticket_loeschen', 'helpdesk.delete'));
        $this->assertTrue($this->permissions->groupHas('ticket_stornieren', 'helpdesk.cancel'));
        $this->assertFalse($this->permissions->groupHas('ticket_loeschen', 'helpdesk.cancel'));
        $this->assertFalse($this->permissions->groupHas('ticket_stornieren', 'helpdesk.delete'));

        foreach (['helpdesk_agent', 'helpdesk_lead', 'helpdesk_admin'] as $role) {
            $this->assertFalse($this->permissions->roleHas($role, 'helpdesk.delete'), $role . ' löscht standardmäßig keine Tickets');
            $this->assertFalse($this->permissions->roleHas($role, 'helpdesk.cancel'), $role . ' storniert standardmäßig keine Tickets');
        }
        $this->assertTrue($this->permissions->roleHas('admin', 'helpdesk.delete'));
        $this->assertTrue($this->permissions->roleHas('admin', 'helpdesk.cancel'));

        $user = new CurrentUser($this->permissions);
        $user->login(['id' => 3, 'username' => 'agent', 'display_name' => 'Agent', 'role' => 'helpdesk_agent']);
        $this->assertFalse($user->can('helpdesk.delete'));
        $this->assertFalse($user->can('helpdesk.cancel'));

        $user->login(['id' => 3, 'username' => 'agent', 'display_name' => 'Agent', 'role' => 'helpdesk_agent', 'groups' => ['ticket_loeschen']]);
        $this->assertTrue($user->can('helpdesk.delete'));
        $this->assertFalse($user->can('helpdesk.cancel'), 'Die Gruppen sind getrennt');

        $user->login(['id' => 3, 'username' => 'agent', 'display_name' => 'Agent', 'role' => 'helpdesk_agent', 'groups' => ['ticket_stornieren']]);
        $this->assertTrue($user->can('helpdesk.cancel'));
        $this->assertFalse($user->can('helpdesk.delete'));
    }

    public function testAssetDeleteRequiresAdminOrDedicatedGroup(): void
    {
        $this->assertTrue($this->permissions->groupExists('asset_loeschen'));
        $this->assertSame('Darf Assets löschen', $this->permissions->groupLabels()['asset_loeschen'] ?? null);
        $this->assertTrue($this->permissions->groupHas('asset_loeschen', 'assets.delete'));
        $this->assertSame(['assets.delete'], $this->permissions->forGroup('asset_loeschen'));

        $this->assertTrue($this->permissions->roleHas('admin', 'assets.delete'));
        foreach (['assetmanagement', 'lager', 'einkauf', 'helpdesk_agent', 'helpdesk_lead', 'helpdesk_admin', 'readonly', 'portal'] as $role) {
            $this->assertFalse($this->permissions->roleHas($role, 'assets.delete'), $role . ' löscht standardmäßig keine Assets');
            $this->assertFalse($this->permissions->hasEffective($role, [], 'assets.delete'));
            $this->assertTrue($this->permissions->hasEffective($role, ['asset_loeschen'], 'assets.delete'), $role . ' mit Gruppe darf Assets löschen');
        }

        $user = new CurrentUser($this->permissions);
        $user->login(['id' => 4, 'username' => 'lager', 'display_name' => 'Lager', 'role' => 'lager']);
        $this->assertFalse($user->can('assets.delete'));
        $user->login(['id' => 4, 'username' => 'lager', 'display_name' => 'Lager', 'role' => 'lager', 'groups' => ['asset_loeschen']]);
        $this->assertTrue($user->can('assets.delete'));
    }

    public function testSupplierGroupGrantsSupplierManagementWithoutOrderOrAdminRights(): void
    {
        $this->assertTrue($this->permissions->groupExists('lieferanten'));
        $this->assertSame('Darf Lieferanten anlegen', $this->permissions->groupLabels()['lieferanten'] ?? null);
        $this->assertTrue($this->permissions->groupHas('lieferanten', 'suppliers.view'));
        $this->assertTrue($this->permissions->groupHas('lieferanten', 'suppliers.manage'));
        $this->assertFalse($this->permissions->groupHas('lieferanten', 'orders.manage'));
        $this->assertFalse($this->permissions->groupHas('lieferanten', 'settings.manage'));

        foreach (['helpdesk_agent', 'helpdesk_lead', 'helpdesk_admin', 'assetmanagement', 'lager', 'portal'] as $role) {
            $this->assertFalse($this->permissions->roleHas($role, 'suppliers.manage'), $role . ' verwaltet ohne Gruppe keine Lieferanten');
            $this->assertTrue($this->permissions->hasEffective($role, ['lieferanten'], 'suppliers.manage'), $role . ' mit Gruppe verwaltet Lieferanten');
            $this->assertTrue($this->permissions->hasEffective($role, ['lieferanten'], 'suppliers.view'));
            $this->assertFalse($this->permissions->hasEffective($role, ['lieferanten'], 'orders.manage'));
        }
    }

    public function testImpliedGroupsForRoleReflectIncludedPermissions(): void
    {
        $this->assertSame($this->permissions->groupNames(), $this->permissions->impliedGroupsForRole('admin'));
        $this->assertSame(['assetmanagement'], $this->permissions->impliedGroupsForRole('assetmanagement'));
        $this->assertSame(['lieferanten'], $this->permissions->impliedGroupsForRole('einkauf'));
        $this->assertSame(['vorlagen'], $this->permissions->impliedGroupsForRole('helpdesk_lead'));
        $this->assertSame(['vorlagen'], $this->permissions->impliedGroupsForRole('helpdesk_admin'));
        $this->assertSame([], $this->permissions->impliedGroupsForRole('helpdesk_agent'));
        $this->assertSame([], $this->permissions->impliedGroupsForRole('portal'));
    }
}
