<?php

declare(strict_types=1);

use App\Controllers\Helpdesk\HelpdeskAdminController;
use App\Controllers\Helpdesk\HelpdeskCalendarController;
use App\Controllers\Helpdesk\HelpdeskContactController;
use App\Controllers\Helpdesk\HelpdeskApiController;
use App\Controllers\Helpdesk\HelpdeskDashboardController;
use App\Controllers\Helpdesk\HelpdeskReportController;
use App\Controllers\Helpdesk\HelpdeskSupportShiftController;
use App\Controllers\Helpdesk\KnowledgeArticleAttachmentController;
use App\Controllers\Helpdesk\KnowledgeBaseController;
use App\Controllers\Helpdesk\PortalController;
use App\Controllers\Helpdesk\QuickReportController;
use App\Controllers\Helpdesk\TaskAttachmentController;
use App\Controllers\Helpdesk\TaskController;
use App\Controllers\Helpdesk\TicketAttachmentController;
use App\Controllers\Helpdesk\TicketController;
use App\Core\Container;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;

/**
 * Help Desk / Ticketsystem: Agentenbereich (/helpdesk), Benutzerportal (/portal), JSON-API (/api/helpdesk).
 * Jede Route trägt eine Berechtigung (siehe config/permissions.php). Der Schalter HELPDESK_ENABLED
 * steuert die Navigation und den Scheduler; die Routen bleiben registriert und rein berechtigungsgeschützt.
 */
return static function (Router $router, Container $c): void {
    $dash = static fn (): HelpdeskDashboardController => $c->get(HelpdeskDashboardController::class);
    $shifts = static fn (): HelpdeskSupportShiftController => $c->get(HelpdeskSupportShiftController::class);
    $tickets = static fn (): TicketController => $c->get(TicketController::class);
    $tasks = static fn (): TaskController => $c->get(TaskController::class);
    $taskFiles = static fn (): TaskAttachmentController => $c->get(TaskAttachmentController::class);
    $calendar = static fn (): HelpdeskCalendarController => $c->get(HelpdeskCalendarController::class);
    $contacts = static fn (): HelpdeskContactController => $c->get(HelpdeskContactController::class);
    $files = static fn (): TicketAttachmentController => $c->get(TicketAttachmentController::class);
    $kb = static fn (): KnowledgeBaseController => $c->get(KnowledgeBaseController::class);
    $kbFiles = static fn (): KnowledgeArticleAttachmentController => $c->get(KnowledgeArticleAttachmentController::class);
    $reports = static fn (): HelpdeskReportController => $c->get(HelpdeskReportController::class);
    $admin = static fn (): HelpdeskAdminController => $c->get(HelpdeskAdminController::class);
    $api = static fn (): HelpdeskApiController => $c->get(HelpdeskApiController::class);
    $portal = static fn (): PortalController => $c->get(PortalController::class);
    $quick = static fn (): QuickReportController => $c->get(QuickReportController::class);

    // ------------------------------------------------------------------ Öffentliche Störungsmeldung
    // Ohne Anmeldung erreichbar (Link aus der Help-Desk-Administration). Melder, Rechner und
    // AD-Daten werden serverseitig ermittelt; CSRF-Schutz und Netz-/Ratenbegrenzung greifen im Controller.
    $router->get('/stoerung', static fn (Request $r): Response => $quick()->form($r), null, true);
    $router->post('/stoerung', static fn (Request $r): Response => $quick()->store($r), null, true);
    $router->get('/stoerung/gesendet', static fn (Request $r): Response => $quick()->done($r), null, true);
    // Personenauswahl im Zusatzfeld „Zusätzlicher Benutzer“: Suche und Übernahme aus dem Telefonbuch.
    $router->get('/stoerung/benutzer', static fn (Request $r): Response => $quick()->searchPeople($r), null, true);
    $router->post('/stoerung/benutzer/uebernehmen', static fn (Request $r): Response => $quick()->adoptPerson($r), null, true);

    // ------------------------------------------------------------------ Agentenbereich
    $router->get('/helpdesk', static fn (Request $r): Response => $dash()->index($r), 'helpdesk.view');
    $router->post('/helpdesk/erwaehnungen/gelesen', static fn (Request $r): Response => $dash()->mentionsReadAll($r), 'helpdesk.view');
    $router->post('/helpdesk/erwaehnungen/{id}/gelesen', static fn (Request $r): Response => $dash()->mentionRead($r), 'helpdesk.view');
    $router->post('/helpdesk/support-shift/claim', static fn (Request $r): Response => $shifts()->claim($r), 'helpdesk.view');

    $router->get('/helpdesk/tickets', static fn (Request $r): Response => $tickets()->index($r), 'helpdesk.view');
    $router->get('/helpdesk/tickets/export', static fn (Request $r): Response => $tickets()->export($r), 'helpdesk.export');
    $router->get('/helpdesk/tickets/new', static fn (Request $r): Response => $tickets()->create($r), 'helpdesk.create');
    $router->post('/helpdesk/tickets', static fn (Request $r): Response => $tickets()->store($r), 'helpdesk.create');
    $router->post('/helpdesk/tickets/merge', static fn (Request $r): Response => $tickets()->mergeMany($r), 'helpdesk.merge');
    $router->get('/helpdesk/tickets/{id}', static fn (Request $r): Response => $tickets()->show($r), 'helpdesk.view');
    // Mail-HTML (Beschreibung/Kommentar) als eigenes Dokument für den isolierten Anzeigerahmen
    $router->get('/helpdesk/tickets/{id}/mail-html', static fn (Request $r): Response => $tickets()->mailHtml($r), 'helpdesk.view');
    $router->get('/helpdesk/tickets/{id}/comments/{comment}/mail-html', static fn (Request $r): Response => $tickets()->mailHtml($r), 'helpdesk.view');
    $router->get('/helpdesk/tickets/{id}/edit', static fn (Request $r): Response => $tickets()->edit($r), 'helpdesk.update');
    $router->post('/helpdesk/tickets/{id}', static fn (Request $r): Response => $tickets()->update($r), 'helpdesk.update');
    $router->post('/helpdesk/tickets/{id}/status', static fn (Request $r): Response => $tickets()->status($r), 'helpdesk.update');
    $router->post('/helpdesk/tickets/{id}/mail', static fn (Request $r): Response => $tickets()->sendMail($r), 'helpdesk.comment');
    $router->get('/helpdesk/tickets/{id}/mail/signature', static fn (Request $r): Response => $tickets()->mailSignature($r), 'helpdesk.comment');
    $router->post('/helpdesk/tickets/{id}/assign', static fn (Request $r): Response => $tickets()->assign($r), 'helpdesk.assign');
    $router->post('/helpdesk/tickets/{id}/forward', static fn (Request $r): Response => $tickets()->forward($r), 'helpdesk.assign');
    $router->post('/helpdesk/tickets/{id}/assign-second-level', static fn (Request $r): Response => $tickets()->assignSecondLevel($r), 'helpdesk.assign');
    $router->post('/helpdesk/tickets/{id}/take', static fn (Request $r): Response => $tickets()->takeOver($r), 'helpdesk.assign');
    $router->post('/helpdesk/tickets/{id}/take-permanent', static fn (Request $r): Response => $tickets()->takeOverPermanent($r), 'helpdesk.assign');
    $router->post('/helpdesk/tickets/{id}/release-permanent', static fn (Request $r): Response => $tickets()->releasePermanentAssignment($r), 'helpdesk.assign');
    $router->post('/helpdesk/tickets/{id}/merge', static fn (Request $r): Response => $tickets()->merge($r), 'helpdesk.merge');
    $router->post('/helpdesk/tickets/{id}/tags', static fn (Request $r): Response => $tickets()->tags($r), 'helpdesk.update');
    $router->post('/helpdesk/tickets/{id}/watch', static fn (Request $r): Response => $tickets()->watch($r), 'helpdesk.view');
    $router->post('/helpdesk/tickets/{id}/watchers', static fn (Request $r): Response => $tickets()->addWatcher($r), 'helpdesk.update');
    $router->post('/helpdesk/tickets/{id}/watchers/{user}/remove', static fn (Request $r): Response => $tickets()->removeWatcher($r), 'helpdesk.update');
    $router->post('/helpdesk/tickets/{id}/assets', static fn (Request $r): Response => $tickets()->addAsset($r), 'helpdesk.update');
    $router->post('/helpdesk/tickets/{id}/assets/{asset}/remove', static fn (Request $r): Response => $tickets()->removeAsset($r), 'helpdesk.update');
    $router->post('/helpdesk/tickets/{id}/worklogs', static fn (Request $r): Response => $tickets()->addWorklog($r), 'helpdesk.worklog');
    $router->post('/helpdesk/tickets/{id}/worklogs/{worklog}/delete', static fn (Request $r): Response => $tickets()->removeWorklog($r), 'helpdesk.worklog');
    $router->post('/helpdesk/tickets/{id}/relations', static fn (Request $r): Response => $tickets()->addRelation($r), 'helpdesk.update');
    $router->post('/helpdesk/tickets/{id}/relations/{relation}/delete', static fn (Request $r): Response => $tickets()->removeRelation($r), 'helpdesk.update');
    $router->post('/helpdesk/tickets/{id}/delete', static fn (Request $r): Response => $tickets()->delete($r), 'helpdesk.delete');
    // Ticket in eine Aufgabe umwandeln (schließt das Ticket und verknüpft es mit der Aufgabe)
    // Termin aus dem Ticket: Datumsvorschläge aus dem Tickettext (KI) und Anlage im Help-Desk-Kalender
    $router->get('/helpdesk/tickets/{id}/termin-vorschlaege', static fn (Request $r): Response => $calendar()->suggestions($r), 'helpdesk.update');
    $router->post('/helpdesk/tickets/{id}/termin', static fn (Request $r): Response => $calendar()->storeFromTicket($r), 'helpdesk.update');
    $router->post('/helpdesk/tickets/{id}/in-aufgabe', static fn (Request $r): Response => $tasks()->convert($r), 'helpdesk.tasks');

    // Kommentare und Anhänge (Agent)
    $router->post('/helpdesk/tickets/{id}/comments', static fn (Request $r): Response => $files()->comment($r), 'helpdesk.comment');
    $router->post('/helpdesk/tickets/{id}/comments/{comment}/pin', static fn (Request $r): Response => $files()->pinComment($r), 'helpdesk.comment');
    $router->post('/helpdesk/tickets/{id}/attachments', static fn (Request $r): Response => $files()->upload($r), 'helpdesk.comment');
    $router->get('/helpdesk/tickets/{id}/attachments/{document}', static fn (Request $r): Response => $files()->download($r), 'portal.view');
    $router->post('/helpdesk/tickets/{id}/attachments/{document}/delete', static fn (Request $r): Response => $files()->delete($r), 'helpdesk.update');

    // Aufgaben („Alle Aufgaben“ und „Meine Aufgaben“). „Meine“ und „neu“ sind vor der {id}-Route registriert.
    // Kalender des Help Desk (Tag/Arbeitswoche/Monat) – sichtbar für alle Agenten, Pflege mit helpdesk.update
    $router->get('/helpdesk/kalender', static fn (Request $r): Response => $calendar()->index($r), 'helpdesk.view');
    $router->get('/helpdesk/kalender/neu', static fn (Request $r): Response => $calendar()->create($r), 'helpdesk.update');
    $router->post('/helpdesk/kalender', static fn (Request $r): Response => $calendar()->store($r), 'helpdesk.update');
    $router->get('/helpdesk/kalender/{id}', static fn (Request $r): Response => $calendar()->edit($r), 'helpdesk.view');
    $router->post('/helpdesk/kalender/{id}', static fn (Request $r): Response => $calendar()->update($r), 'helpdesk.update');
    $router->post('/helpdesk/kalender/{id}/loeschen', static fn (Request $r): Response => $calendar()->delete($r), 'helpdesk.update');
    $router->post('/helpdesk/kalender/{id}/checkliste', static fn (Request $r): Response => $calendar()->checklist($r), 'helpdesk.update');

    // Kontaktverzeichnis des Help Desk – gemeinsames Adressbuch, jeder Agent darf lesen und schreiben
    $router->get('/helpdesk/kontakte', static fn (Request $r): Response => $contacts()->index($r), 'helpdesk.view');
    $router->get('/helpdesk/kontakte/neu', static fn (Request $r): Response => $contacts()->create($r), 'helpdesk.update');
    $router->post('/helpdesk/kontakte', static fn (Request $r): Response => $contacts()->store($r), 'helpdesk.update');
    $router->get('/helpdesk/kontakte/{id}', static fn (Request $r): Response => $contacts()->edit($r), 'helpdesk.view');
    $router->post('/helpdesk/kontakte/{id}', static fn (Request $r): Response => $contacts()->update($r), 'helpdesk.update');
    $router->post('/helpdesk/kontakte/{id}/loeschen', static fn (Request $r): Response => $contacts()->delete($r), 'helpdesk.update');

    $router->get('/helpdesk/aufgaben', static fn (Request $r): Response => $tasks()->index($r), 'helpdesk.tasks');
    $router->get('/helpdesk/aufgaben/meine', static fn (Request $r): Response => $tasks()->mine($r), 'helpdesk.tasks');
    $router->get('/helpdesk/aufgaben/neu', static fn (Request $r): Response => $tasks()->create($r), 'helpdesk.tasks');
    $router->post('/helpdesk/aufgaben', static fn (Request $r): Response => $tasks()->store($r), 'helpdesk.tasks');
    $router->get('/helpdesk/aufgaben/{id}', static fn (Request $r): Response => $tasks()->show($r), 'helpdesk.tasks');
    $router->get('/helpdesk/aufgaben/{id}/mail-html', static fn (Request $r): Response => $tasks()->mailHtml($r), 'helpdesk.tasks');
    $router->get('/helpdesk/aufgaben/{id}/journal/{entry}/mail-html', static fn (Request $r): Response => $tasks()->mailHtml($r), 'helpdesk.tasks');
    $router->post('/helpdesk/aufgaben/{id}/annehmen', static fn (Request $r): Response => $tasks()->claim($r), 'helpdesk.tasks');
    $router->post('/helpdesk/aufgaben/{id}/zuweisen', static fn (Request $r): Response => $tasks()->assign($r), 'helpdesk.tasks.assign');
    $router->post('/helpdesk/aufgaben/{id}/status', static fn (Request $r): Response => $tasks()->status($r), 'helpdesk.tasks');
    $router->post('/helpdesk/aufgaben/{id}/kategorie', static fn (Request $r): Response => $tasks()->category($r), 'helpdesk.tasks');
    $router->post('/helpdesk/aufgaben/{id}/faelligkeit', static fn (Request $r): Response => $tasks()->dueDate($r), 'helpdesk.tasks');
    $router->post('/helpdesk/aufgaben/{id}/kommentare', static fn (Request $r): Response => $tasks()->comment($r), 'helpdesk.tasks');
    $router->post('/helpdesk/aufgaben/{id}/kommentare/{comment}/pin', static fn (Request $r): Response => $tasks()->pinComment($r), 'helpdesk.tasks');
    $router->post('/helpdesk/aufgaben/{id}/anhaenge', static fn (Request $r): Response => $taskFiles()->upload($r), 'helpdesk.tasks');
    $router->get('/helpdesk/aufgaben/{id}/anhaenge/{document}', static fn (Request $r): Response => $taskFiles()->download($r), 'helpdesk.tasks');
    $router->post('/helpdesk/aufgaben/{id}/anhaenge/{document}/loeschen', static fn (Request $r): Response => $taskFiles()->delete($r), 'helpdesk.tasks');

    // Wissensdatenbank
    $router->get('/helpdesk/knowledge', static fn (Request $r): Response => $kb()->index($r), 'knowledgebase.view');
    $router->get('/helpdesk/knowledge/new', static fn (Request $r): Response => $kb()->create($r), 'knowledgebase.manage');
    $router->post('/helpdesk/knowledge', static fn (Request $r): Response => $kb()->store($r), 'knowledgebase.manage');
    $router->get('/helpdesk/knowledge/{id}', static fn (Request $r): Response => $kb()->show($r), 'knowledgebase.view');
    $router->get('/helpdesk/knowledge/{id}/edit', static fn (Request $r): Response => $kb()->edit($r), 'knowledgebase.manage');
    $router->post('/helpdesk/knowledge/{id}', static fn (Request $r): Response => $kb()->update($r), 'knowledgebase.manage');
    $router->post('/helpdesk/knowledge/{id}/tickets', static fn (Request $r): Response => $kb()->linkTicket($r), 'knowledgebase.manage');
    $router->post('/helpdesk/knowledge/{id}/tickets/{ticket}/unlink', static fn (Request $r): Response => $kb()->unlinkTicket($r), 'knowledgebase.manage');
    $router->post('/helpdesk/knowledge/{id}/attachments', static fn (Request $r): Response => $kbFiles()->upload($r), 'knowledgebase.manage');
    $router->get('/helpdesk/knowledge/{id}/attachments/{document}', static fn (Request $r): Response => $kbFiles()->download($r), 'knowledgebase.view');
    $router->post('/helpdesk/knowledge/{id}/attachments/{document}/delete', static fn (Request $r): Response => $kbFiles()->delete($r), 'knowledgebase.manage');

    // Berichte
    $router->get('/helpdesk/reports', static fn (Request $r): Response => $reports()->index($r), 'helpdesk.reports');
    $router->get('/helpdesk/reports/export', static fn (Request $r): Response => $reports()->export($r), 'helpdesk.export');

    // Administration – je Bereich eigene Berechtigung; der Bereich wird aus dem Pfad gelesen.
    // Die Übersicht selbst prüft das Recht des gewählten Bereichs im Controller, damit auch die
    // Vorlagenrolle („helpdesk.templates“) hereinkommt und nur ihren Reiter sieht.
    $router->get('/helpdesk/admin', static fn (Request $r): Response => $admin()->index($r), null);
    $router->get('/helpdesk/admin/mail', static fn (Request $r): Response => $admin()->mail($r), 'helpdesk.admin');
    $router->post('/helpdesk/admin/mail/allow-sender', static fn (Request $r): Response => $admin()->allowMailSender($r), 'helpdesk.admin');
    $router->post('/helpdesk/admin/quick-report', static fn (Request $r): Response => $admin()->saveQuickReport($r), 'helpdesk.admin');
    $router->post('/helpdesk/admin/error-origins', static fn (Request $r): Response => $admin()->saveErrorOrigins($r), 'helpdesk.admin');
    $router->post('/helpdesk/admin/reply-templates', static fn (Request $r): Response => $admin()->saveReplyTemplates($r), 'helpdesk.admin');
    $router->post('/helpdesk/admin/notifications', static fn (Request $r): Response => $admin()->saveNotifications($r), 'helpdesk.admin');
    // Autovervollständigung für das Feld „Sammelkonten“ (Anmeldenamen aus Telefonbuch, Mitarbeitern, lokalen Konten).
    $router->get('/api/helpdesk/quick-report/accounts/suggest', static fn (Request $r): Response => $admin()->suggestSharedAccounts($r), 'helpdesk.admin');
    foreach (HelpdeskAdminController::KINDS as $kind => [, $permission]) {
        $router->get('/helpdesk/admin/' . $kind . '/new', static fn (Request $r): Response => $admin()->create($r), $permission);
        $router->post('/helpdesk/admin/' . $kind, static fn (Request $r): Response => $admin()->store($r), $permission);
        $router->get('/helpdesk/admin/' . $kind . '/{id}/edit', static fn (Request $r): Response => $admin()->edit($r), $permission);
        $router->post('/helpdesk/admin/' . $kind . '/{id}', static fn (Request $r): Response => $admin()->update($r), $permission);
        $router->post('/helpdesk/admin/' . $kind . '/{id}/toggle', static fn (Request $r): Response => $admin()->toggle($r), $permission);
    }

    // ------------------------------------------------------------------ Benutzerportal
    $router->get('/portal', static fn (Request $r): Response => $portal()->index($r), 'portal.view');
    $router->get('/portal/tickets', static fn (Request $r): Response => $portal()->tickets($r), 'portal.view');
    $router->get('/portal/tickets/new', static fn (Request $r): Response => $portal()->create($r), 'portal.create');
    $router->post('/portal/tickets', static fn (Request $r): Response => $portal()->store($r), 'portal.create');
    $router->get('/portal/tickets/{id}', static fn (Request $r): Response => $portal()->show($r), 'portal.view');
    $router->get('/portal/tickets/{id}/mail-html', static fn (Request $r): Response => $portal()->mailHtml($r), 'portal.view');
    $router->get('/portal/tickets/{id}/comments/{comment}/mail-html', static fn (Request $r): Response => $portal()->mailHtml($r), 'portal.view');
    $router->post('/portal/tickets/{id}/comments', static fn (Request $r): Response => $files()->comment($r), 'portal.view');
    $router->post('/portal/tickets/{id}/attachments', static fn (Request $r): Response => $files()->upload($r), 'portal.view');
    $router->get('/portal/tickets/{id}/attachments/{document}', static fn (Request $r): Response => $files()->download($r), 'portal.view');
    $router->post('/portal/tickets/{id}/reopen', static fn (Request $r): Response => $portal()->reopen($r), 'portal.view');
    $router->get('/portal/knowledge', static fn (Request $r): Response => $portal()->knowledge($r), 'knowledgebase.view');
    $router->get('/portal/knowledge/{id}', static fn (Request $r): Response => $portal()->article($r), 'knowledgebase.view');
    $router->get('/portal/knowledge/{id}/attachments/{document}', static fn (Request $r): Response => $kbFiles()->download($r), 'knowledgebase.view');

    // ------------------------------------------------------------------ JSON-API
    $router->get('/api/helpdesk/tickets/search', static fn (Request $r): Response => $api()->searchTickets($r), 'portal.view');
    $router->get('/api/helpdesk/tickets/{id}', static fn (Request $r): Response => $api()->ticket($r), 'portal.view');
    $router->get('/api/helpdesk/tags/suggest', static fn (Request $r): Response => $api()->suggestTags($r), 'helpdesk.view');
    $router->get('/api/helpdesk/categories/{id}/children', static fn (Request $r): Response => $api()->children($r), 'portal.view');
    $router->get('/api/helpdesk/agents', static fn (Request $r): Response => $api()->agents($r), 'helpdesk.view');
    $router->get('/api/helpdesk/templates', static fn (Request $r): Response => $api()->templates($r), 'portal.view');
    $router->get('/api/helpdesk/templates/{id}', static fn (Request $r): Response => $api()->template($r), 'portal.view');
    $router->get('/api/helpdesk/employees/{id}/assets', static fn (Request $r): Response => $api()->employeeAssets($r), 'helpdesk.view');
    $router->get('/api/helpdesk/people/search', static fn (Request $r): Response => $api()->searchPeople($r), 'helpdesk.view');
    $router->post('/api/helpdesk/people/adopt', static fn (Request $r): Response => $api()->adoptPerson($r), 'helpdesk.view');
    $router->post('/api/helpdesk/people/create', static fn (Request $r): Response => $api()->createPerson($r), 'helpdesk.view');
    $router->get('/api/helpdesk/knowledge/suggest', static fn (Request $r): Response => $api()->suggestArticles($r), 'knowledgebase.view');
    $router->post('/api/helpdesk/ai/verbessern', static fn (Request $r): Response => $api()->improve($r), 'portal.view');
    $router->post('/api/helpdesk/ai/wortvorschlaege', static fn (Request $r): Response => $api()->suggestWords($r), 'portal.view');
    $router->post('/api/helpdesk/ai/korrigieren', static fn (Request $r): Response => $api()->proofread($r), 'portal.view');
    // Rechtschreibprüfung (Kontextmenü und Komfortleiste der Help-Desk-Textfelder): Vorprüfung, Vorschläge, Basis-Korrektur und persönliches Wörterbuch
    $router->get('/api/helpdesk/rechtschreibung/vorschlaege', static fn (Request $r): Response => $api()->spellcheckSuggestions($r), 'portal.view');
    $router->post('/api/helpdesk/rechtschreibung/pruefen', static fn (Request $r): Response => $api()->spellcheckCheckWords($r), 'portal.view');
    $router->post('/api/helpdesk/rechtschreibung/korrigieren', static fn (Request $r): Response => $api()->spellcheckProofread($r), 'portal.view');
    $router->post('/api/helpdesk/rechtschreibung/woerterbuch', static fn (Request $r): Response => $api()->spellcheckAddWord($r), 'portal.view');
    $router->post('/api/helpdesk/rechtschreibung/woerterbuch/entfernen', static fn (Request $r): Response => $api()->spellcheckRemoveWord($r), 'portal.view');
};
