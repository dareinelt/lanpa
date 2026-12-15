<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\ConflictException;
use App\Exceptions\ForbiddenException;
use App\Exceptions\ValidationException;
use App\Repositories\EmployeeRepository;
use App\Repositories\TicketCommentRepository;
use App\Repositories\TicketMasterDataRepository;
use App\Repositories\TicketRelationRepository;
use App\Repositories\TicketRepository;
use App\Repositories\TicketRuleRepository;
use App\Repositories\TicketTagRepository;
use App\Repositories\TicketWorklogRepository;
use App\Security\CurrentUser;
use App\Services\Helpdesk\MentionService;
use App\Services\Helpdesk\SecondLevelReminderService;
use App\Services\Helpdesk\SupportShiftService;
use App\Services\Helpdesk\TicketMergeService;
use App\Services\Helpdesk\TicketRuleService;
use App\Services\Helpdesk\TicketService;
use App\Support\RichText;
use Tests\Support\DatabaseTestCase;

/** Kernabläufe des Ticketsystems gegen die Test-Datenbank (Anlage, Workflow, SLA, Zuweisung, Kommentare, Merge). */
final class TicketServiceIntegrationTest extends DatabaseTestCase
{
    private int $agentId;
    private int $agent2Id;
    private int $portalUserId;
    private int $requesterEmployeeId;
    private int $otherEmployeeId;

    protected function setUp(): void
    {
        parent::setUp();
        $employees = $this->c->get(EmployeeRepository::class);
        $this->requesterEmployeeId = $employees->create(['first_name' => 'Max', 'last_name' => 'Melder', 'display_name' => 'Max Melder', 'email' => 'max@example.test', 'department' => 'Vertrieb', 'source' => 'manual', 'is_active' => 1]);
        $this->otherEmployeeId = $employees->create(['first_name' => 'Olga', 'last_name' => 'Other', 'display_name' => 'Olga Other', 'email' => 'olga@example.test', 'source' => 'manual', 'is_active' => 1]);
        $this->agentId = $this->createUser('hd-agent', 'helpdesk_agent', null);
        $this->agent2Id = $this->createUser('hd-agent2', 'helpdesk_agent', null);
        $this->portalUserId = $this->createUser('portal-user', 'lager', $this->requesterEmployeeId);
        $this->loginAs($this->agentId, 'helpdesk_agent');
    }

    private function createUser(string $username, string $role, ?int $employeeId): int
    {
        $stmt = $this->pdo->prepare("INSERT INTO users (username, display_name, email, role_id, auth_source, employee_id, is_active) SELECT ?, ?, ?, id, 'local', ?, 1 FROM roles WHERE name = ?");
        $stmt->execute([$username, ucfirst($username), $username . '@example.test', $employeeId, $role]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<int,string> $groups */
    private function loginAs(int $userId, string $role, array $groups = []): void
    {
        $this->c->get(CurrentUser::class)->login(['id' => $userId, 'username' => 'u' . $userId, 'display_name' => 'User ' . $userId, 'role' => $role, 'groups' => $groups]);
    }

    private function service(): TicketService
    {
        return $this->c->get(TicketService::class);
    }

    private function tickets(): TicketRepository
    {
        return $this->c->get(TicketRepository::class);
    }

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private function createTicket(array $overrides = [], string $source = 'web'): array
    {
        $type = $this->c->get(TicketMasterDataRepository::class)->typeByCode('incident');

        return $this->service()->create(array_merge([
            'subject' => 'Notebook startet nicht',
            'description' => 'Nach dem Update bleibt der Bildschirm schwarz.',
            'ticket_type_id' => $type['id'],
            'requester_employee_id' => $this->requesterEmployeeId,
            'impact' => 1,
            'urgency' => 2,
        ], $overrides), $source);
    }

    // ------------------------------------------------------------------ Anlage

    public function testCreateAssignsNumberPrioritySlaAndEvents(): void
    {
        $ticket = $this->createTicket(['tags' => 'Notebook, Boot']);

        $this->assertMatches('/^HD-\d{4}-\d{6}$/', (string) $ticket['number']);
        $this->assertSame('new', $ticket['status_code']);
        $this->assertSame('normal', $ticket['priority_code'], 'Matrix Impact 1 × Dringlichkeit 2 → Stufe 2');
        $this->assertNotNull($ticket['sla_id'], 'Standard-SLA zugeordnet');
        $this->assertNotNull($ticket['response_due_at']);
        $this->assertNotNull($ticket['resolution_due_at']);
        $this->assertTrue($ticket['resolution_due_at'] > $ticket['response_due_at']);
        $this->assertSame('Max Melder', $ticket['requester_name']);
        $this->assertSame('boot,notebook', implode(',', array_map('strtolower', explode(',', (string) $ticket['tag_names']))));

        $events = $this->service()->timeline((int) $ticket['id']);
        $this->assertTrue(count($events) >= 1);
        $this->assertSame('created', $events[0]['type']);

        // Zweites Ticket → laufende Nummer +1
        $second = $this->createTicket();
        $this->assertSame((int) substr((string) $ticket['number'], -6) + 1, (int) substr((string) $second['number'], -6));
    }

    public function testCreateValidatesRequiredFields(): void
    {
        $e = $this->assertThrows(ValidationException::class, fn () => $this->service()->create(['subject' => 'x'], 'web'));
        $errors = $e->errors();
        $this->assertTrue(isset($errors['subject']));
        $this->assertTrue(isset($errors['description']));
    }

    /** Agenten legen Tickets für die meldende Person an – ohne Auswahl wird der Agent nicht als Melder eingetragen. */
    public function testAgentTicketWithoutRequesterDoesNotUseAgentAsRequester(): void
    {
        $ticket = $this->createTicket(['requester_employee_id' => null]);

        $this->assertNull($ticket['requester_employee_id']);
        $this->assertNull($ticket['requester_user_id'], 'Der anlegende Agent ist nicht der Melder');
        $this->assertSame($this->agentId, (int) $ticket['created_by'], 'Ersteller bleibt der Agent');
    }

    public function testCriticalPriorityGetsCriticalSla(): void
    {
        $ticket = $this->createTicket(['impact' => 3, 'urgency' => 3]);
        $this->assertSame('critical', $ticket['priority_code']);
        $this->assertSame('Kritisch', $ticket['sla_name']);
        // 15 Minuten Reaktionszeit (24/7-SLA) ab Anlage
        $diff = (strtotime((string) $ticket['response_due_at']) - strtotime((string) $ticket['created_at'])) / 60;
        $this->assertEquals(15, $diff);
    }

    // ------------------------------------------------------------------ Workflow

    public function testStatusWorkflowWithSlaPauseAndResolution(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];

        $ticket = $this->service()->changeStatus($id, 'in_progress');
        $this->assertSame('in_progress', $ticket['status_code']);

        $pauseUntil = date('Y-m-d H:i', strtotime('+2 days'));
        $ticket = $this->service()->changeStatus($id, 'waiting_feedback', 'Bitte Screenshot senden', null, null, null, false, $pauseUntil);
        $this->assertSame('waiting_feedback', $ticket['status_code']);
        $this->assertNotNull($ticket['sla_paused_at'], 'SLA pausiert im Wartestatus');
        $this->assertNotNull($ticket['paused_until'], 'Pausenende ist gespeichert');

        $ticket = $this->service()->changeStatus($id, 'in_progress');
        $this->assertNull($ticket['sla_paused_at'], 'SLA läuft wieder');
        $this->assertNull($ticket['paused_until'], 'Pausenende wird beim Fortsetzen geleert');

        // resolved ohne Lösung → Fehler
        $this->assertThrows(ValidationException::class, fn () => $this->service()->changeStatus($id, 'resolved'));

        $ticket = $this->service()->changeStatus($id, 'resolved', null, 'BIOS zurückgesetzt, Gerät startet wieder.');
        $this->assertSame('resolved', $ticket['status_code']);
        $this->assertNotNull($ticket['resolved_at']);
        $this->assertSame('met', $ticket['sla_resolution_state']);

        $ticket = $this->service()->changeStatus($id, 'closed');
        $this->assertSame('closed', $ticket['status_code']);
        $this->assertNotNull($ticket['closed_at']);

        // Ungültiger Übergang closed → waiting_feedback
        $this->assertThrows(ValidationException::class, fn () => $this->service()->changeStatus($id, 'waiting_feedback'), 'nicht erlaubt');

        // Wiedereröffnung zählt hoch
        $ticket = $this->service()->changeStatus($id, 'in_progress', 'Problem tritt erneut auf');
        $this->assertSame('in_progress', $ticket['status_code']);
        $this->assertSame(1, (int) $ticket['reopen_count']);
        $this->assertNull($ticket['resolved_at']);
    }

    public function testCustomPauseReasonFromStatusCatalog(): void
    {
        $masterData = $this->c->get(TicketMasterDataRepository::class);
        $statusId = $masterData->createIn('ticket_statuses', [
            'code' => 'waiting_approval',
            'name' => 'Warten auf Freigabe',
            'category' => 'pending',
            'color' => 'neutral',
            'pauses_sla' => 1,
            'is_active' => 1,
            'sort_order' => 75,
        ]);

        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];
        $this->service()->changeStatus($id, 'in_progress');

        $transitions = $this->service()->availableTransitions($this->service()->get($id));
        $pause = null;
        foreach ($transitions as $transition) {
            if ($transition['code'] === 'waiting_approval') {
                $pause = $transition;
            }
        }
        $this->assertNotNull($pause, 'Katalogstatus erscheint als Pausengrund');
        $this->assertSame(1, (int) $pause['is_pause']);
        $this->assertSame(1, (int) $pause['requires_pause_until']);

        $ticket = $this->service()->changeStatus($id, 'waiting_approval', null, null, null, null, false, date('Y-m-d H:i', strtotime('+2 days')));
        $this->assertSame('waiting_approval', $ticket['status_code']);
        $this->assertNotNull($ticket['paused_until']);

        $ticket = $this->service()->changeStatus($id, 'in_progress');
        $this->assertSame('in_progress', $ticket['status_code']);
        $this->assertNull($ticket['paused_until']);

        $masterData->updateIn('ticket_statuses', $statusId, ['is_active' => 0]);
        $codes = array_column($this->service()->availableTransitions($this->service()->get($id)), 'code');
        $this->assertFalse(in_array('waiting_approval', $codes, true), 'Deaktivierte Pausengründe verschwinden aus der Auswahl');
    }

    public function testCancelRequiresPermissionAndReason(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];

        // Agenten stornieren standardmäßig nicht – erst die Berechtigungsgruppe gibt frei.
        $this->assertThrows(ForbiddenException::class, fn () => $this->service()->changeStatus($id, 'cancelled', null, null, 'Doppelt gemeldet'));

        $this->loginAs($this->agentId, 'helpdesk_agent', ['ticket_stornieren']);
        $this->assertThrows(ValidationException::class, fn () => $this->service()->changeStatus($id, 'cancelled'));
        $ticket = $this->service()->changeStatus($id, 'cancelled', null, null, 'Doppelt gemeldet');
        $this->assertSame('cancelled', $ticket['status_code']);
    }

    public function testDeleteRequiresPermission(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];

        $this->assertThrows(ForbiddenException::class, fn () => $this->service()->delete($id));

        $this->loginAs($this->agentId, 'helpdesk_agent', ['ticket_loeschen']);
        $this->service()->delete($id);
        $this->assertNull($this->tickets()->find($id));
    }

    public function testOptimisticLockingDetectsConcurrentUpdate(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];
        $version = (int) $ticket['version'];
        $this->service()->update($id, ['subject' => 'Geändert A', 'description' => $ticket['description'], 'ticket_type_id' => $ticket['ticket_type_id']], $version);
        $this->assertThrows(ConflictException::class, fn () => $this->service()->update($id, ['subject' => 'Geändert B', 'description' => $ticket['description'], 'ticket_type_id' => $ticket['ticket_type_id']], $version));
    }

    // ------------------------------------------------------------------ Zuweisung

    public function testAssignAndTakeOverSetStatusOpen(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];
        $group = $this->c->get(TicketMasterDataRepository::class)->groupByName('Client Support');

        $ticket = $this->service()->assign($id, $this->agent2Id, (int) $group['id']);
        $this->assertSame($this->agent2Id, (int) $ticket['assignee_user_id']);
        $this->assertSame('Client Support', $ticket['group_name']);
        $this->assertSame('open', $ticket['status_code'], 'Zuweisung hebt „neu“ auf „offen“');

        $ticket = $this->service()->takeOver($id);
        $this->assertSame($this->agentId, (int) $ticket['assignee_user_id']);

        $this->assertThrows(ValidationException::class, fn () => $this->service()->assign($id, 999999, null));
    }

    public function testForwardMarksTicketAndTakeOverAcknowledges(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];
        $group = $this->c->get(TicketMasterDataRepository::class)->groupByName('Client Support');

        $forwarded = $this->service()->forward($id, $this->agent2Id, (int) $group['id'], false);
        $this->assertSame($this->agent2Id, (int) $forwarded['assignee_user_id']);
        $this->assertSame($this->agent2Id, (int) $forwarded['forwarded_to_user_id']);
        $this->assertSame($this->agentId, (int) $forwarded['forwarded_by_user_id']);
        $this->assertNotNull($forwarded['forwarded_at']);
        $this->assertNull($forwarded['forward_acknowledged_at']);
        $this->assertSame('Client Support', $forwarded['group_name'], 'Gruppenwechsel beim Weiterleiten');
        $this->assertCount(1, $this->tickets()->pendingForwards($this->agent2Id));
        $this->assertCount(0, $this->tickets()->pendingForwards($this->agentId));

        $this->loginAs($this->agent2Id, 'helpdesk_agent');
        $this->assertTrue($this->service()->isForwardedTo($this->tickets()->find($id), $this->agent2Id));

        $taken = $this->service()->takeOver($id);
        $this->assertSame($this->agent2Id, (int) $taken['assignee_user_id']);
        $this->assertNotNull($taken['forward_acknowledged_at'], 'Übernehmen quittiert die Weiterleitung');
        $this->assertFalse($this->service()->isForwardedTo($taken, $this->agent2Id));
        $this->assertCount(0, $this->tickets()->pendingForwards($this->agent2Id));
    }

    public function testPendingForwardsSkipsClosedTickets(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];

        $this->service()->forward($id, $this->agent2Id);
        $this->assertCount(1, $this->tickets()->pendingForwards($this->agent2Id));

        // Systemseitiges Schließen (etwa HelpdeskSchedulerService::autoClose) lässt die Weiterleitungsmarker stehen.
        $this->service()->changeStatus($id, 'closed', null, null, null, null, true);

        $this->assertCount(0, $this->tickets()->pendingForwards($this->agent2Id), 'Geschlossene Tickets lassen sich nicht mehr übernehmen');
    }

    public function testForwardRejectsSelfAndUnknownAssignee(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];

        $this->assertThrows(ValidationException::class, fn () => $this->service()->forward($id, $this->agentId));
        $this->assertThrows(ValidationException::class, fn () => $this->service()->forward($id, 999999));
    }

    public function testAssignToOtherClearsOpenForward(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];

        $this->service()->forward($id, $this->agent2Id, null, true, null, 'Bitte übernehmen');
        $reassigned = $this->service()->assign($id, $this->agentId, null);

        $this->assertNull($reassigned['forwarded_to_user_id']);
        $this->assertNull($reassigned['forwarded_at']);
        $this->assertNull($reassigned['forward_acknowledged_at']);
        $this->assertNull($reassigned['forward_reason'], 'Neuzuweisung verwirft den Weiterleitungsgrund');
    }

    public function testForwardStoresOptionalReason(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];

        $forwarded = $this->service()->forward($id, $this->agent2Id, null, true, null, "  Bitte   wegen\nDrucker  ");
        $this->assertSame('Bitte wegen Drucker', $forwarded['forward_reason'], 'Grund wird normalisiert gespeichert');

        $events = array_values(array_filter($this->service()->timeline($id), static fn (array $e): bool => $e['type'] === 'forwarded'));
        $this->assertCount(1, $events);
        $payload = json_decode((string) $events[0]['payload'], true);
        $this->assertSame('Bitte wegen Drucker', $payload['reason'] ?? null, 'Grund steht im Ereignis-Payload');

        // Ohne Grund bleibt das Feld leer.
        $this->service()->assign($id, $this->agentId, null);
        $plain = $this->service()->forward($id, $this->agent2Id);
        $this->assertNull($plain['forward_reason']);
    }

    public function testTakeOverPermanentAssignsTicketIsIdempotentAndAcknowledgesForward(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];

        $perm = $this->service()->takeOverPermanent($id);
        $this->assertSame($this->agentId, (int) $perm['assignee_user_id']);
        $this->assertSame(1, (int) $perm['is_permanent_assignment']);
        $this->assertNotNull($perm['permanent_assigned_at']);
        $this->assertSame('open', $perm['status_code'], 'Permanente Übernahme hebt „neu“ auf „offen“');

        $permEvents = array_values(array_filter($this->service()->timeline($id), static fn (array $e): bool => $e['type'] === 'permanent_assigned'));
        $this->assertCount(1, $permEvents);

        // Erneuter Aufruf durch denselben Agenten ist idempotent
        $versionBefore = (int) $perm['version'];
        $same = $this->service()->takeOverPermanent($id);
        $this->assertSame($versionBefore, (int) $same['version']);
        $permEvents = array_values(array_filter($this->service()->timeline($id), static fn (array $e): bool => $e['type'] === 'permanent_assigned'));
        $this->assertCount(1, $permEvents);

        // Weitergeleitetes Ticket permanent übernehmen quittiert die Weiterleitung
        $this->service()->forward($id, $this->agent2Id, null, true, null, 'Übernehmen');
        $this->loginAs($this->agent2Id, 'helpdesk_agent');
        $perm2 = $this->service()->takeOverPermanent($id);
        $this->assertSame($this->agent2Id, (int) $perm2['assignee_user_id']);
        $this->assertSame(1, (int) $perm2['is_permanent_assignment']);
        $this->assertNotNull($perm2['forward_acknowledged_at']);
        $this->assertFalse($this->service()->isForwardedTo($perm2, $this->agent2Id));

        // Abgeschlossene Tickets können nicht permanent übernommen werden
        $this->service()->changeStatus($id, 'closed', null, 'Erledigt.');
        $this->assertThrows(ValidationException::class, fn () => $this->service()->takeOverPermanent($id));
    }

    public function testPermanentAssignmentIsExcludedFromSecondLevelClaimAndReminders(): void
    {
        $permanent = $this->createTicket(['subject' => 'Dauerhaft bei Agent 1']);
        $regular = $this->createTicket(['subject' => 'Regulär offen']);
        $permId = (int) $permanent['id'];
        $regId = (int) $regular['id'];

        $this->service()->takeOverPermanent($permId);
        $this->service()->takeOver($regId);

        // Beide Tickets auf vor zwei Tagen zurückdatieren, damit sie in die 2nd-Level-Logik fallen
        $past = gmdate('Y-m-d H:i:s', strtotime('-2 days'));
        $this->pdo->prepare('UPDATE tickets SET created_at = ? WHERE id IN (?, ?)')->execute([$past, $permId, $regId]);

        $this->loginAs($this->agent2Id, 'helpdesk_agent');
        $this->c->get(SupportShiftService::class)->claim(SupportShiftService::SECOND_LEVEL);

        $permAfter = $this->tickets()->find($permId);
        $regAfter = $this->tickets()->find($regId);
        $this->assertSame($this->agentId, (int) $permAfter['assignee_user_id'], 'Permanent übernommenes Ticket bleibt bei Agent 1');
        $this->assertSame(1, (int) $permAfter['is_permanent_assignment']);
        $this->assertSame($this->agent2Id, (int) $regAfter['assignee_user_id'], 'Reguläres Ticket geht an den neuen 2nd Level');

        // 2nd-Level-Erinnerung (Glocke) und 23:59-Tagesabschluss ignorieren das permanent übernommene Ticket
        $reminders = $this->c->get(SecondLevelReminderService::class);
        $pendingIds = array_column($reminders->notificationsFor($this->agent2Id), 'id');
        $this->assertFalse(in_array($permId, $pendingIds, true), 'Permanent übernommenes Ticket erscheint nicht in der 2nd-Level-Glocke');
        $this->assertTrue(in_array($regId, $pendingIds, true), 'Reguläres Ticket erscheint in der 2nd-Level-Glocke');

        $created = $reminders->createMissedComments(new \DateTimeImmutable('+2 days', new \DateTimeZone('UTC')));
        $this->assertSame(1, $created, 'Nur das reguläre Ticket erhält die 23:59-Notiz');
        $comments = $this->c->get(TicketCommentRepository::class);
        $this->assertCount(0, $comments->forTicket($permId, true));
        $this->assertCount(1, $comments->forTicket($regId, true));
    }

    public function testPermanentAssignmentLifecycleOnAssignStatusReleaseAndRules(): void
    {
        $ticket = $this->createTicket(['subject' => 'Lebenszyklus permanent']);
        $id = (int) $ticket['id'];
        $group = $this->c->get(TicketMasterDataRepository::class)->groupByName('Client Support');

        $this->service()->takeOverPermanent($id);

        // Gruppenänderung ohne Bearbeiterwechsel erhält die permanente Übernahme
        $sameAssignee = $this->service()->assign($id, $this->agentId, (int) $group['id']);
        $this->assertSame(1, (int) $sameAssignee['is_permanent_assignment']);

        // Eigener Statuswechsel erhält die permanente Übernahme
        $inProgress = $this->service()->changeStatus($id, 'in_progress');
        $this->assertSame(1, (int) $inProgress['is_permanent_assignment']);

        // Regel mit set_assignee überschreibt ein permanent übernommenes Ticket nicht
        $this->c->get(TicketRuleRepository::class)->create([
            'name' => 'Auto-Zuweisung Agent 2',
            'trigger_event' => 'updated',
            'conditions' => json_encode(['all' => []]),
            'actions' => json_encode(['set_assignee' => $this->agent2Id]),
            'sort_order' => 1,
            'stop_processing' => 0,
            'is_active' => 1,
        ]);
        $this->c->get(TicketRuleService::class)->apply('updated', $this->tickets()->find($id), $this->agentId, 'Agent');
        $afterRule = $this->tickets()->find($id);
        $this->assertSame($this->agentId, (int) $afterRule['assignee_user_id']);
        $this->assertSame(1, (int) $afterRule['is_permanent_assignment']);

        // Aufheben belässt den Bearbeiter, entfernt aber den Schutz vor der 2nd-Level-Übernahme und Regeln
        $released = $this->service()->releasePermanentAssignment($id);
        $this->assertSame($this->agentId, (int) $released['assignee_user_id']);
        $this->assertSame(0, (int) $released['is_permanent_assignment']);
        $this->assertNull($released['permanent_assigned_at']);
        $this->assertContains('permanent_released', array_column($this->service()->timeline($id), 'type'));

        // Nach dem Aufheben greift auch die Regel wieder
        $this->c->get(TicketRuleService::class)->apply('updated', $this->tickets()->find($id), $this->agentId, 'Agent');
        $this->assertSame($this->agent2Id, (int) $this->tickets()->find($id)['assignee_user_id']);

        // Manueller Bearbeiterwechsel (assign) und Weiterleiten setzen die Markierung zurück
        $this->service()->takeOverPermanent($id);
        $reassigned = $this->service()->assign($id, $this->agent2Id, null);
        $this->assertSame(0, (int) $reassigned['is_permanent_assignment']);
        $this->assertNull($reassigned['permanent_assigned_at']);

        // Übernahme durch anderen Agenten via Statuswechsel (in_progress aus open) setzt die Markierung zurück
        $t2 = $this->createTicket(['subject' => 'Übernahme durch Statuswechsel']);
        $t2Id = (int) $t2['id'];
        $this->service()->takeOverPermanent($t2Id);
        $this->loginAs($this->agent2Id, 'helpdesk_agent');
        $takenByStatus = $this->service()->changeStatus($t2Id, 'in_progress');
        $this->assertSame($this->agent2Id, (int) $takenByStatus['assignee_user_id']);
        $this->assertSame(0, (int) $takenByStatus['is_permanent_assignment']);
    }

    // ------------------------------------------------------------------ Schließen

    public function testClosingUnassignedTicketKeepsCloserAsAssignee(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];
        $this->assertNull($ticket['assignee_user_id'], 'Frisches Ticket ist nicht zugewiesen');

        $closed = $this->service()->changeStatus($id, 'closed', null, 'Neustart hat geholfen.');

        $this->assertSame('closed', $closed['status_code']);
        $this->assertSame($this->agentId, (int) $closed['assignee_user_id'], 'Der schließende Agent bleibt als Bearbeiter eingetragen');
        $this->assertSame('Hd-agent', $closed['assignee_name']);
        $this->assertContains('assigned', array_column($this->service()->timeline($id), 'type'), 'Übernahme wird im Verlauf dokumentiert');
    }

    public function testClosingTicketReassignsToClosingAgent(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];
        // Etwa der automatisch eingetragene 2nd Level des Tages.
        $this->service()->assign($id, $this->agent2Id, null);

        $closed = $this->service()->changeStatus($id, 'closed', null, 'Gerät getauscht.');

        $this->assertSame($this->agentId, (int) $closed['assignee_user_id'], 'Der schließende Agent löst den bisherigen Bearbeiter ab');
        $this->assertSame('Hd-agent', $closed['assignee_name']);
        $this->assertContains('assigned', array_column($this->service()->timeline($id), 'type'), 'Wechsel wird im Verlauf dokumentiert');
    }

    public function testAcceptingTicketAssignsActingAgent(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];
        $this->service()->assign($id, $this->agent2Id, null);

        $accepted = $this->service()->changeStatus($id, 'in_progress');

        $this->assertSame('in_progress', $accepted['status_code']);
        $this->assertSame($this->agentId, (int) $accepted['assignee_user_id'], 'Wer das Ticket annimmt, wird Bearbeiter');
    }

    public function testResumingPausedTicketKeepsAssignee(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];
        $this->loginAs($this->agent2Id, 'helpdesk_agent');
        $this->service()->changeStatus($id, 'in_progress');
        $this->service()->changeStatus($id, 'waiting_feedback', null, null, null, null, false, date('Y-m-d H:i', strtotime('+1 day')));

        // Ein Kollege setzt die Pausierung fort – der Bearbeiter bleibt.
        $this->loginAs($this->agentId, 'helpdesk_agent');
        $resumed = $this->service()->changeStatus($id, 'in_progress');

        $this->assertSame('in_progress', $resumed['status_code']);
        $this->assertSame($this->agent2Id, (int) $resumed['assignee_user_id'], 'Fortsetzen nach Pausierung ist keine Übernahme');
    }

    public function testForwardedAgentAcceptsForwardByStatusChange(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];
        $this->service()->forward($id, $this->agent2Id);

        $this->loginAs($this->agent2Id, 'helpdesk_agent');
        $accepted = $this->service()->changeStatus($id, 'in_progress');

        $this->assertSame($this->agent2Id, (int) $accepted['assignee_user_id']);
        $this->assertNotNull($accepted['forward_acknowledged_at'], 'Bearbeiten quittiert die Weiterleitung');
        $this->assertFalse($this->service()->isForwardedTo($accepted, $this->agent2Id));
        $this->assertCount(0, $this->tickets()->pendingForwards($this->agent2Id));
        $this->assertContains('forward_accepted', array_column($this->service()->timeline($id), 'type'));
    }

    public function testSystemStatusChangeKeepsAssignee(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];
        $this->service()->assign($id, $this->agent2Id, null);

        // Wiedereröffnung durch den Melder läuft als Systemwechsel.
        $this->service()->changeStatus($id, 'in_progress', 'Melder hat geantwortet.', null, null, null, true);

        $this->assertSame($this->agent2Id, (int) $this->service()->get($id)['assignee_user_id'], 'Automatische Wechsel ändern den Bearbeiter nicht');
    }

    public function testSystemCloseDoesNotAssignCloser(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];

        $closed = $this->service()->changeStatus($id, 'closed', null, 'Automatisch geschlossen.', null, null, true);

        $this->assertNull($closed['assignee_user_id'], 'Automatische Schließungen tragen keinen Bearbeiter ein');
    }

    // ------------------------------------------------------------------ Bilder in der Lösung

    public function testResolutionKeepsPastedImages(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];
        // So schickt der Abschlussdialog einen per STRG+V eingefügten Screenshot: als Data-URI im Text.
        $image = '![Bild](data:image/jpeg;base64,' . str_repeat('A', 4000) . ')';
        $resolution = "Fehlerdialog beim Start:\n" . $image;

        $closed = $this->service()->changeStatus($id, 'closed', null, $resolution);

        $this->assertSame($resolution, (string) $closed['resolution'], 'Die Bilddaten bleiben in der Lösung erhalten.');
        $this->assertSame($resolution, (string) $this->tickets()->find($id)['resolution'], 'Die Lösung passt vollständig in die Spalte (MEDIUMTEXT).');
        $this->assertStringContains('class="text-image"', RichText::toHtml($resolution), 'Die Ticketansicht rendert das Bild.');
        $this->assertSame("Fehlerdialog beim Start:\n[Bild]", RichText::toPlain($resolution), 'E-Mails erhalten nur den Platzhalter.');
    }

    public function testResolutionLengthIsLimited(): void
    {
        $ticket = $this->createTicket();

        $this->assertThrows(
            ValidationException::class,
            fn () => $this->service()->changeStatus((int) $ticket['id'], 'closed', null, str_repeat('a', TicketService::MAX_TEXT_CHARS + 1)),
            'zu lang'
        );
    }

    // ------------------------------------------------------------------ Kommentare

    public function testCommentsVisibilityAndAutoStatusChange(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];
        $this->service()->changeStatus($id, 'in_progress');

        $this->service()->addComment($id, 'Interne Notiz: Gerät ist bekannt.', 'internal');
        $comment = $this->service()->addComment($id, 'Wir prüfen das.', 'public');
        $this->assertSame('public', $comment['type']);
        $ticket = $this->service()->get($id);
        $this->assertNotNull($ticket['first_response_at'], 'Erste öffentliche Agentenantwort setzt first_response_at');
        $this->assertSame('met', $ticket['sla_response_state']);

        $this->service()->changeStatus($id, 'waiting_feedback', null, null, null, null, false, date('Y-m-d H:i', strtotime('+1 day')));

        // Portalnutzer sieht nur öffentliche Kommentare, Antwort setzt Status zurück
        $this->loginAs($this->portalUserId, 'lager');
        $visible = $this->service()->comments($this->service()->getVisible($id));
        $this->assertCount(1, $visible);
        $this->service()->addComment($id, 'Screenshot anbei.', 'public', 'portal');
        $ticket = $this->service()->get($id);
        $this->assertSame('in_progress', $ticket['status_code']);

        $this->loginAs($this->agentId, 'helpdesk_agent');
        $this->assertCount(3, $this->service()->comments($this->service()->get($id)));
        $this->assertSame(2, $this->c->get(TicketCommentRepository::class)->countForTicket($id, 'public'));
    }

    public function testInternalNoteMentionNotifiesAgentUntilTicketIsOpened(): void
    {
        $id = (int) $this->createTicket()['id'];
        $mentions = $this->c->get(MentionService::class);

        $this->service()->addComment($id, '@hd-agent2 bitte kurz prüfen', 'public');
        $this->service()->addComment($id, 'Ich selbst: @hd-agent', 'internal');
        $note = $this->service()->addComment($id, '@hd-agent2 bitte kurz prüfen', 'internal');

        $this->loginAs($this->agent2Id, 'helpdesk_agent');
        $unread = $mentions->unreadForCurrentUser();
        $this->assertCount(1, $unread, 'Nur die interne Notiz löst eine Erwähnung aus');
        $this->assertSame((int) $note['id'], (int) $unread[0]['comment_id']);
        $this->assertSame($id, (int) $unread[0]['ticket_id']);

        $mentions->markTicketRead($id);
        $this->assertCount(0, $mentions->unreadForCurrentUser());

        $this->loginAs($this->agentId, 'helpdesk_agent');
        $this->assertCount(0, $mentions->unreadForCurrentUser(), 'Selbsterwähnung erzeugt keine Benachrichtigung');
    }

    public function testCommunicationEntriesCanBePinned(): void
    {
        $id = (int) $this->createTicket()['id'];
        $this->service()->addComment($id, 'Erster Eintrag', 'public');
        $second = $this->service()->addComment($id, 'Zweiter Eintrag', 'public');
        $secondId = (int) $second['id'];

        $this->service()->setCommentPinned($id, $secondId, true);

        $pinned = $this->service()->comments($this->service()->get($id));
        $this->assertSame(['Zweiter Eintrag', 'Erster Eintrag'], array_column($pinned, 'body'));
        $this->assertSame(1, (int) $pinned[0]['is_pinned']);
        $this->assertTrue($pinned[0]['pinned_at'] !== null, 'Anheftung muss einen Zeitstempel erhalten');

        $this->service()->setCommentPinned($id, $secondId, false);

        $unpinned = $this->service()->comments($this->service()->get($id));
        $this->assertSame(['Erster Eintrag', 'Zweiter Eintrag'], array_column($unpinned, 'body'));
        $this->assertSame(0, (int) $unpinned[1]['is_pinned']);
        $this->assertTrue($unpinned[1]['pinned_at'] === null, 'Gelöste Anheftung darf keinen Zeitstempel behalten');
    }

    public function testPinningRequiresAgentRole(): void
    {
        $id = (int) $this->createTicket()['id'];
        $comment = $this->service()->addComment($id, 'Erster Eintrag', 'public');
        $commentId = (int) $comment['id'];
        $this->loginAs($this->portalUserId, 'lager');

        $this->assertThrows(ForbiddenException::class, function () use ($id, $commentId): void {
            $this->service()->setCommentPinned($id, $commentId, true);
        });
        $this->loginAs($this->agentId, 'helpdesk_agent');
        $this->assertSame(0, (int) $this->service()->comments($this->service()->get($id))[0]['is_pinned']);
    }

    public function testPinningRejectsCommentOfAnotherTicket(): void
    {
        $firstId = (int) $this->createTicket()['id'];
        $secondId = (int) $this->createTicket()['id'];
        $foreign = $this->service()->addComment($firstId, 'Gehört zum ersten Ticket', 'public');
        $foreignId = (int) $foreign['id'];

        $this->assertThrows(ValidationException::class, function () use ($secondId, $foreignId): void {
            $this->service()->setCommentPinned($secondId, $foreignId, true);
        });
        $this->assertSame(0, (int) $this->service()->comments($this->service()->get($firstId))[0]['is_pinned']);
    }

    // ------------------------------------------------------------------ Portal-Sichtbarkeit

    public function testPortalUserSeesOnlyOwnTickets(): void
    {
        $own = $this->createTicket();
        $foreign = $this->createTicket(['requester_employee_id' => $this->otherEmployeeId]);

        $this->loginAs($this->portalUserId, 'lager');
        $this->assertTrue($this->service()->canView($this->service()->get((int) $own['id'])));
        $this->assertFalse($this->service()->canView($this->service()->get((int) $foreign['id'])));
        $this->assertThrows(ForbiddenException::class, fn () => $this->service()->getVisible((int) $foreign['id']));

        $mine = $this->tickets()->search(['visible_user_id' => $this->portalUserId, 'view' => 'portal_open'], 'created_at', 'desc', 50, 0);
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $mine);
        $this->assertContains((int) $own['id'], $ids);
        $this->assertFalse(in_array((int) $foreign['id'], $ids, true));

        // Portalnutzer darf kein Ticket schließen
        $this->assertThrows(ForbiddenException::class, fn () => $this->service()->changeStatus((int) $own['id'], 'cancelled', null, null, 'x'));
    }

    /**
     * „Zusätzlicher Benutzer“ (`affected_employee_id`): Nicht-Agenten sehen Tickets, die sie
     * selbst eröffnet haben, und solche, bei denen sie als zusätzlicher Benutzer eingetragen
     * sind. Alle übrigen Tickets bleiben verborgen.
     */
    public function testPortalUserSeesTicketsWhereTheyAreTheAdditionalUser(): void
    {
        $additionalTicket = $this->createTicket(['affected_employee_id' => $this->otherEmployeeId]);
        $foreign = $this->createTicket();

        $additional = $this->createUser('olga', 'lager', $this->otherEmployeeId);
        $this->loginAs($additional, 'lager');

        $this->assertSame((int) $additionalTicket['id'], (int) $this->service()->getVisible((int) $additionalTicket['id'])['id'], 'Zusätzlicher Benutzer sieht das Ticket');
        $this->assertThrows(ForbiddenException::class, fn () => $this->service()->getVisible((int) $foreign['id']));

        $filters = ['visible_user_id' => $additional, 'view' => 'portal_open'];
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $this->tickets()->search($filters, 'created_at', 'desc', 50, 0));
        $this->assertContains((int) $additionalTicket['id'], $ids, 'Portalliste zeigt das Ticket mit zusätzlichem Benutzer');
        $this->assertFalse(in_array((int) $foreign['id'], $ids, true), 'Fremde Tickets bleiben verborgen');
        $this->assertSame(1, $this->tickets()->countSearch($filters));
    }

    /**
     * Ueber das Intranet angemeldete Konten haben ggf. keine Verknuepfung zu ihrem
     * Mitarbeiterdatensatz (`users.employee_id` bleibt leer). Eigene Tickets – etwa aus der
     * Stoerungsmeldung, die nur den Mitarbeiter kennt – muessen trotzdem sichtbar bleiben.
     */
    public function testPortalUserWithoutEmployeeLinkSeesOwnTicketsByUsername(): void
    {
        $this->c->get(EmployeeRepository::class)->update($this->requesterEmployeeId, ['username' => 'dreinelt']);
        $own = $this->createQuickReport();
        $foreign = $this->createTicket(['requester_employee_id' => $this->otherEmployeeId]);

        $unlinked = $this->createUser('dreinelt', 'lager', null);
        $this->loginAs($unlinked, 'lager');

        $this->assertTrue($this->service()->canView($this->service()->get((int) $own['id'])), 'Ticket des eigenen Mitarbeiters');
        $this->assertThrows(ForbiddenException::class, fn () => $this->service()->getVisible((int) $foreign['id']));

        $mine = $this->tickets()->search(['visible_user_id' => $unlinked, 'view' => 'portal_open'], 'created_at', 'desc', 50, 0);
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $mine);
        $this->assertContains((int) $own['id'], $ids, 'Portalliste zeigt das eigene Ticket');
        $this->assertFalse(in_array((int) $foreign['id'], $ids, true));
    }

    /** Rueckfall auf die E-Mail-Adresse, wenn der Anmeldename nicht im Mitarbeiterbestand steht. */
    public function testPortalUserWithoutEmployeeLinkSeesOwnTicketsByEmail(): void
    {
        $own = $this->createQuickReport();
        $unlinked = $this->createUser('unbekannt', 'lager', null);
        $this->pdo->prepare("UPDATE users SET email = 'max@example.test' WHERE id = ?")->execute([$unlinked]);

        $this->loginAs($unlinked, 'lager');
        $this->assertTrue($this->service()->canView($this->service()->get((int) $own['id'])));
    }

    /**
     * Sammelkonto: kein Mitarbeiterdatensatz (keine Personalnummer), nur Anmeldename und
     * E-Mail-Adresse. Die Störungsmeldung legt den Melder dann ohne Mitarbeiter-ID an und
     * schreibt Anmeldename und E-Mail-Adresse direkt ins Ticket. Die Portalliste muss die
     * Anfragen trotzdem finden – sonst steht dort „0 Anfragen“.
     */
    public function testSharedAccountWithoutEmployeeRecordSeesOwnReports(): void
    {
        $own = $this->createQuickReport([
            'reporter' => [
                'display_name' => 'Empfang',
                'username' => 'empfang',
                'email' => 'Empfang@Example.Test',
                'host' => 'PC-EMP-01',
            ],
            'affected_employee_id' => $this->otherEmployeeId,
        ]);
        $this->assertNull($own['requester_employee_id'], 'Sammelkonto hat keine Personalnummer');
        $this->assertSame('empfang@example.test', $own['requester_email']);

        $shared = $this->createUser('empfang', 'lager', null);
        $this->loginAs($shared, 'lager');

        $this->assertTrue($this->service()->canView($this->service()->get((int) $own['id'])));
        $this->assertSame((int) $own['id'], (int) $this->service()->getVisible((int) $own['id'])['id']);

        $filters = ['visible_user_id' => $shared, 'view' => 'portal_open'];
        $this->assertSame(1, $this->tickets()->countSearch($filters), 'Portalzähler zeigt die vorhandene Anfrage');
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $this->tickets()->search($filters, 'created_at', 'desc', 50, 0));
        $this->assertContains((int) $own['id'], $ids);

        // Fremde Konten sehen das Ticket weiterhin nicht.
        $other = $this->createUser('kollege', 'lager', null);
        $this->loginAs($other, 'lager');
        $this->assertFalse($this->service()->canView($this->service()->get((int) $own['id'])));
        $this->assertSame(0, $this->tickets()->countSearch(['visible_user_id' => $other, 'view' => 'portal_open']));
    }

    /** Zuordnung allein über den Anmeldenamen, wenn das Konto keine E-Mail-Adresse hat. */
    public function testSharedAccountWithoutEmailMatchesByUsername(): void
    {
        $own = $this->createQuickReport([
            'reporter' => ['display_name' => 'Empfang', 'username' => 'empfang', 'host' => 'PC-EMP-01'],
        ]);
        $this->assertNull($own['requester_email']);

        $shared = $this->createUser('empfang', 'lager', null);
        $this->pdo->prepare('UPDATE users SET email = NULL WHERE id = ?')->execute([$shared]);
        $this->loginAs($shared, 'lager');

        $this->assertTrue($this->service()->canView($this->service()->get((int) $own['id'])));
        $this->assertSame(1, $this->tickets()->countSearch(['visible_user_id' => $shared, 'view' => 'portal_open']));
    }

    public function testPortalCreateIgnoresAgentOnlyFields(): void
    {
        $this->loginAs($this->portalUserId, 'lager');
        $ticket = $this->service()->create([
            'subject' => 'Drucker druckt nicht',
            'description' => 'Fehlermeldung Papierstau, aber kein Papier eingeklemmt.',
            'impact' => 1,
            'urgency' => 1,
            'assignee_user_id' => $this->agentId,
            'priority_id' => 4,
        ], 'portal');
        $this->assertSame('portal', $ticket['source']);
        $this->assertSame($this->requesterEmployeeId, (int) $ticket['requester_employee_id'], 'Melder aus Benutzerkonto');
        $this->assertSame($this->portalUserId, (int) $ticket['requester_user_id']);
        $this->assertNull($ticket['assignee_user_id'], 'Bearbeiter nicht vom Portal setzbar');
        $this->assertSame('low', $ticket['priority_code'], 'Priorität aus Matrix, nicht aus Eingabe');
    }

    // ------------------------------------------------------------------ Störungsformular (öffentlich)

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private function createQuickReport(array $overrides = []): array
    {
        $type = $this->c->get(TicketMasterDataRepository::class)->typeByCode('incident');

        return $this->service()->create(array_merge([
            'subject' => 'Drucker im 2. OG defekt',
            'description' => 'Der Drucker meldet Papierstau, obwohl kein Papier eingeklemmt ist.',
            'ticket_type_id' => $type['id'],
            'reporter' => [
                'employee_id' => $this->requesterEmployeeId,
                'display_name' => 'Max Melder',
                'username' => 'mmelder',
                'host' => 'PC-01',
            ],
        ], $overrides), 'form');
    }

    public function testQuickReportUsesChosenAffectedEmployee(): void
    {
        $ticket = $this->createQuickReport(['affected_employee_id' => $this->otherEmployeeId]);

        $this->assertSame('form', $ticket['source']);
        $this->assertSame($this->requesterEmployeeId, (int) $ticket['requester_employee_id'], 'Melder bleibt der erkannte Anwender');
        $this->assertSame($this->otherEmployeeId, (int) $ticket['affected_employee_id'], 'Auswahl aus „Zusätzlicher Benutzer“');
    }

    public function testQuickReportFallsBackToReporterWithoutAffectedEmployee(): void
    {
        $ticket = $this->createQuickReport();

        $this->assertSame($this->requesterEmployeeId, (int) $ticket['requester_employee_id']);
        $this->assertSame($this->requesterEmployeeId, (int) $ticket['affected_employee_id'], 'ohne Auswahl ist der Melder betroffen');
    }

    // ------------------------------------------------------------------ Tags / Worklog / Beziehungen

    public function testTagsWorklogAndRelations(): void
    {
        $a = $this->createTicket();
        $b = $this->createTicket(['subject' => 'Zweites Notebook']);
        $idA = (int) $a['id'];

        $this->service()->setTags($idA, 'vip, hardware, VIP');
        $names = array_map(static fn (array $t): string => (string) $t['name'], $this->c->get(TicketTagRepository::class)->forTicket($idA));
        $this->assertCount(2, $names);

        $log = $this->service()->addWorklog($idA, ['minutes' => 45, 'activity' => 'analysis', 'note' => 'Logs geprüft']);
        $this->assertSame(45, (int) $log['minutes']);
        $this->assertSame(45, $this->c->get(TicketWorklogRepository::class)->totalMinutes($idA));
        $this->assertThrows(ValidationException::class, fn () => $this->service()->addWorklog($idA, ['minutes' => 0, 'activity' => 'analysis']));

        $this->service()->addRelation($idA, (string) $b['number'], 'related');
        $relations = $this->c->get(TicketRelationRepository::class)->forTicket($idA);
        $this->assertCount(1, $relations);
        $this->assertThrows(ValidationException::class, fn () => $this->service()->addRelation($idA, (string) $a['number'], 'related'));
    }

    // ------------------------------------------------------------------ Zusammenführen

    public function testMergeMovesCommentsAndCancelsSource(): void
    {
        $source = $this->createTicket(['subject' => 'Duplikat']);
        $target = $this->createTicket(['subject' => 'Original']);
        $this->service()->addComment((int) $source['id'], 'Kommentar am Duplikat', 'public');

        $result = $this->c->get(TicketMergeService::class)->merge((int) $source['id'], (string) $target['number']);
        $this->assertSame((int) $target['id'], (int) $result['id']);

        $sourceAfter = $this->service()->get((int) $source['id']);
        $this->assertSame((int) $target['id'], (int) $sourceAfter['merged_into_ticket_id']);
        $this->assertSame('cancelled', $sourceAfter['status_code'], 'Quelle wird als „Storniert“ abgeschlossen');
        $this->assertSame(1, $this->c->get(TicketCommentRepository::class)->countForTicket((int) $target['id'], 'public'));

        // Zusammengeführtes Ticket ist in Listen ausgeblendet
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $this->tickets()->search(['view' => 'all'], 'created_at', 'desc', 100, 0));
        $this->assertFalse(in_array((int) $source['id'], $ids, true));
        $this->assertThrows(ValidationException::class, fn () => $this->service()->addComment((int) $source['id'], 'geht nicht mehr', 'public'), 'schreibgeschützt');
    }

    public function testMergeStoresReasonAndNote(): void
    {
        $source = $this->createTicket(['subject' => 'Duplikat']);
        $target = $this->createTicket(['subject' => 'Original']);

        $result = $this->c->get(TicketMergeService::class)->merge((int) $source['id'], (string) $target['number'], [
            'reason_code' => 'same_topic',
            'reason_note' => '  gleiche   Störung  ',
        ]);

        $sourceAfter = $this->service()->get((int) $source['id']);
        $this->assertSame('Thema identisch – gleiche Störung (' . $target['number'] . ')', $sourceAfter['close_reason']);

        $comment = $this->pdo->query('SELECT body FROM ticket_comments WHERE ticket_id = ' . (int) $target['id'] . " AND type = 'internal' ORDER BY id DESC LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        $this->assertStringContains('Grund: Thema identisch – gleiche Störung', (string) ($comment['body'] ?? ''));
        $this->assertNull($result['merge_mail'], 'Ohne Auftrag zur Information geht keine E-Mail raus.');
    }

    public function testMergeRejectsUnknownReason(): void
    {
        $source = $this->createTicket(['subject' => 'Duplikat']);
        $target = $this->createTicket(['subject' => 'Original']);

        $this->assertThrows(ValidationException::class, fn () => $this->c->get(TicketMergeService::class)->merge((int) $source['id'], (string) $target['number'], ['reason_code' => 'unbekannt']));

        $this->assertSame('new', $this->service()->get((int) $source['id'])['status_code'], 'Das Quellticket bleibt unverändert.');
    }

    public function testMergeIntoClosedTargetKeepsTargetClosed(): void
    {
        $source = $this->createTicket(['subject' => 'Duplikat']);
        $target = $this->createTicket(['subject' => 'Original']);
        $targetId = (int) $target['id'];
        $this->service()->changeStatus($targetId, 'in_progress');
        $this->service()->changeStatus($targetId, 'resolved', null, 'Gerät getauscht.');
        $this->service()->changeStatus($targetId, 'closed');
        $this->service()->addComment((int) $source['id'], 'Kommentar am Duplikat', 'public');

        $result = $this->c->get(TicketMergeService::class)->merge((int) $source['id'], (string) $target['number']);

        $this->assertSame($targetId, (int) $result['id']);
        $this->assertSame('closed', $this->service()->get($targetId)['status_code'], 'Das geschlossene Zielticket bleibt geschlossen.');
        $this->assertSame($targetId, (int) $this->service()->get((int) $source['id'])['merged_into_ticket_id']);
        $this->assertSame(1, $this->c->get(TicketCommentRepository::class)->countForTicket($targetId, 'public'));
    }

    public function testMergeRejectsCancelledTarget(): void
    {
        $source = $this->createTicket(['subject' => 'Duplikat']);
        $target = $this->createTicket(['subject' => 'Verworfen']);
        $this->loginAs($this->agentId, 'helpdesk_agent', ['ticket_stornieren']);
        $this->service()->changeStatus((int) $target['id'], 'cancelled', null, null, 'Nicht benötigt');

        $this->assertThrows(
            ValidationException::class,
            fn () => $this->c->get(TicketMergeService::class)->merge((int) $source['id'], (string) $target['number']),
        );

        $this->assertSame('new', $this->service()->get((int) $source['id'])['status_code'], 'Das Quellticket bleibt unverändert.');
    }

    public function testMergeComposeDataListsReasons(): void
    {
        $source = $this->createTicket();

        $compose = $this->c->get(TicketMergeService::class)->composeData($this->service()->get((int) $source['id']));

        $this->assertSame('duplicate', $compose['default_reason']);
        $this->assertCount(count(TicketMergeService::REASONS), $compose['reasons']);
        $this->assertSame('Duplikat', $compose['reasons'][0]['name']);
        $this->assertSame('max@example.test', $compose['requester']['email']);
        $this->assertStringContains('{{ziel}}', $compose['body_html']);
    }

    public function testMergeManyMergesAllSourcesIntoChosenTarget(): void
    {
        $sourceA = $this->createTicket(['subject' => 'Duplikat A']);
        $sourceB = $this->createTicket(['subject' => 'Duplikat B']);
        $target = $this->createTicket(['subject' => 'Original']);
        $this->service()->addComment((int) $sourceA['id'], 'Kommentar A', 'public');
        $this->service()->addComment((int) $sourceB['id'], 'Kommentar B', 'public');

        $result = $this->c->get(TicketMergeService::class)->mergeMany([
            (int) $sourceA['id'],
            (int) $sourceB['id'],
            (int) $target['id'],
            (int) $sourceA['id'],
        ], (string) $target['number']);

        $this->assertSame((int) $target['id'], (int) $result['target']['id']);
        $this->assertSame([], $result['errors']);
        $this->assertSame([$sourceA['number'], $sourceB['number']], array_column($result['merged'], 'number'));

        foreach ([$sourceA, $sourceB] as $source) {
            $after = $this->service()->get((int) $source['id']);
            $this->assertSame((int) $target['id'], (int) $after['merged_into_ticket_id']);
            $this->assertSame('cancelled', $after['status_code']);
        }
        $this->assertSame(2, $this->c->get(TicketCommentRepository::class)->countForTicket((int) $target['id'], 'public'));
        $this->assertSame('new', $this->service()->get((int) $target['id'])['status_code'], 'Das Zielticket bleibt offen.');
    }

    public function testMergeManyMergesSingleSourceIntoChosenTarget(): void
    {
        $source = $this->createTicket(['subject' => 'Duplikat']);
        $target = $this->createTicket(['subject' => 'Original']);

        $result = $this->c->get(TicketMergeService::class)->mergeMany(
            [(int) $source['id'], (int) $target['id']],
            (string) $target['number'],
        );

        $this->assertSame([], $result['errors']);
        $this->assertSame([$source['number']], array_column($result['merged'], 'number'));
        $this->assertSame((int) $target['id'], (int) $this->service()->get((int) $source['id'])['merged_into_ticket_id']);
        $this->assertSame('new', $this->service()->get((int) $target['id'])['status_code'], 'Das Zielticket bleibt offen.');
    }

    public function testMergeManyRequiresAnotherTicketBesidesTarget(): void
    {
        $target = $this->createTicket();

        $this->assertThrows(
            ValidationException::class,
            fn () => $this->c->get(TicketMergeService::class)->mergeMany([(int) $target['id']], (string) $target['number']),
        );
        $this->assertSame('new', $this->service()->get((int) $target['id'])['status_code']);
    }

    public function testMergeManyKeepsGoingWhenOneSourceFails(): void
    {
        $source = $this->createTicket(['subject' => 'Duplikat']);
        $target = $this->createTicket(['subject' => 'Original']);

        $result = $this->c->get(TicketMergeService::class)->mergeMany([(int) $source['id'], 999999], (string) $target['number']);

        $this->assertSame([$source['number']], array_column($result['merged'], 'number'));
        $this->assertCount(1, $result['errors']);
        $this->assertStringContains('#999999', $result['errors'][0]);
        $this->assertSame((int) $target['id'], (int) $this->service()->get((int) $source['id'])['merged_into_ticket_id']);
    }

    // ------------------------------------------------------------------ Suche / Ansichten

    public function testViewCountsAndSearch(): void
    {
        $t = $this->createTicket(['subject' => 'Einzigartiger Suchbegriff Xylophon']);
        $this->service()->assign((int) $t['id'], $this->agentId, null);

        $counts = $this->tickets()->viewCounts($this->agentId);
        $this->assertTrue($counts['mine_open'] >= 1);
        $this->assertTrue($counts['open'] >= 1);

        $found = $this->tickets()->search(['q' => 'Xylophon'], 'created_at', 'desc', 10, 0);
        $this->assertCount(1, $found);
        $this->assertSame($t['number'], $found[0]['number']);
        $this->assertCount(1, $this->tickets()->quickSearch((string) $t['number'], 5));
    }

    public function testSuggestForMergeListsClosedButNotCancelledTickets(): void
    {
        $same = $this->createTicket(['subject' => 'Drucker streikt']);
        $other = $this->createTicket(['subject' => 'Drucker streikt (fremd)', 'requester_employee_id' => $this->otherEmployeeId]);
        $closed = $this->createTicket(['subject' => 'Drucker erledigt']);
        $cancelled = $this->createTicket(['subject' => 'Drucker verworfen']);
        $this->loginAs($this->agentId, 'helpdesk_agent', ['ticket_stornieren']);
        $this->service()->changeStatus((int) $cancelled['id'], 'cancelled', null, null, 'Testfall');
        $this->service()->changeStatus((int) $closed['id'], 'in_progress');
        $this->service()->changeStatus((int) $closed['id'], 'resolved', null, 'Drucker getauscht.');
        $this->service()->changeStatus((int) $closed['id'], 'closed');

        // Ohne Suchbegriff nur Tickets derselben meldenden Person
        $rows = $this->tickets()->suggestForMerge('', 10, 0, $this->requesterEmployeeId, null, 'max@example.test');
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $this->assertContains((int) $same['id'], $ids);
        $this->assertContains((int) $closed['id'], $ids, 'Geschlossene Tickets sind als Ziel wählbar.');
        $this->assertFalse(in_array((int) $other['id'], $ids, true), 'Fremde Melder erscheinen nicht ohne Suchbegriff.');
        $this->assertFalse(in_array((int) $cancelled['id'], $ids, true), 'Stornierte Tickets werden nicht vorgeschlagen.');

        // Mit Suchbegriff kommen fremde Treffer hinzu, gleiche Melder und offene Tickets stehen vorn
        $rows = $this->tickets()->suggestForMerge('Drucker', 10, 0, $this->requesterEmployeeId, null, 'max@example.test');
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $this->assertContains((int) $other['id'], $ids);
        $this->assertSame((int) $same['id'], $ids[0], 'Offene Tickets derselben Person stehen oben.');
        $this->assertSame((int) $closed['id'], $ids[1], 'Geschlossene Tickets folgen nach den offenen.');
        $flags = array_column($rows, 'same_requester', 'id');
        $this->assertSame(1, (int) $flags[$same['id']]);
        $this->assertSame(0, (int) $flags[$other['id']]);

        // Das Quellticket selbst wird ausgeschlossen
        $rows = $this->tickets()->suggestForMerge('Drucker', 10, (int) $same['id'], $this->requesterEmployeeId, null, 'max@example.test');
        $this->assertFalse(in_array((int) $same['id'], array_map(static fn (array $r): int => (int) $r['id'], $rows), true));
    }

    // ------------------------------------------------------------------ Ticketaufruf (viewed)

    public function testRecordViewAddsViewedEventForAgentsOnly(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];

        // Portalnutzer löst keinen „viewed“-Eintrag aus
        $this->loginAs($this->portalUserId, 'lager');
        $this->service()->recordView($id);
        $this->assertSame([], $this->viewedEvents($id));

        // Agent löst den Eintrag aus
        $this->loginAs($this->agentId, 'helpdesk_agent');
        $this->service()->recordView($id);
        $this->assertCount(1, $this->viewedEvents($id));
    }

    public function testFirstViewedAtMarksTicketsSeenByAgentsOnly(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];

        $this->assertTrue($this->tickets()->find($id)['first_viewed_at'] === null, 'Frisches Ticket gilt als noch nicht angesehen.');

        // Portalnutzer zählt nicht als Agent
        $this->loginAs($this->portalUserId, 'lager');
        $this->service()->recordView($id);
        $this->assertTrue($this->tickets()->find($id)['first_viewed_at'] === null);

        $this->loginAs($this->agentId, 'helpdesk_agent');
        $this->service()->recordView($id);
        $this->assertNotNull($this->tickets()->find($id)['first_viewed_at'], 'Nach dem Aufruf durch einen Agenten ist das Ticket angesehen.');
    }

    public function testViewedEventsRequireTicketaufrufGroupExceptAdmin(): void
    {
        $ticket = $this->createTicket();
        $id = (int) $ticket['id'];
        $this->service()->recordView($id);

        // Help-Desk-Agent ohne Gruppe „ticketaufruf“ sieht den Aufruf nicht
        $this->loginAs($this->agentId, 'helpdesk_agent');
        $this->assertSame([], $this->viewedEventsIn($this->service()->timelineVisible($id)));

        // Mit Gruppe „ticketaufruf“ wird der Aufruf sichtbar
        $this->loginAs($this->agentId, 'helpdesk_agent', ['ticketaufruf']);
        $this->assertCount(1, $this->viewedEventsIn($this->service()->timelineVisible($id)));

        // Admin sieht den Aufruf unabhängig von Gruppen
        $this->loginAs($this->agentId, 'admin');
        $this->assertCount(1, $this->viewedEventsIn($this->service()->timelineVisible($id)));
    }

    /** @return array<int,array<string,mixed>> */
    private function viewedEvents(int $ticketId): array
    {
        return $this->viewedEventsIn($this->service()->timeline($ticketId));
    }

    /** @param array<int,array<string,mixed>> $events @return array<int,array<string,mixed>> */
    private function viewedEventsIn(array $events): array
    {
        return array_values(array_filter($events, static fn (array $e): bool => ($e['type'] ?? null) === 'viewed'));
    }
}
