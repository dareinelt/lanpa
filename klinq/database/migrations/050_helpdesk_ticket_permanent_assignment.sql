-- 050_helpdesk_ticket_permanent_assignment.sql – permanente Übernahme eines Tickets durch einen Agenten
-- Wählt ein Agent im Ticketdetail unter „Weitere …“ die Option „Permanent übernehmen“, bleibt das
-- Ticket dauerhaft bei ihm zugewiesen und wird bei der Übernahme eines neuen 2nd Level Supports
-- weder automatisch neu zugewiesen noch in der 2nd-Level-Erinnerung / im 23:59-Tagesabschluss
-- berücksichtigt. Ein manueller Bearbeiterwechsel oder das Aufheben der permanenten Übernahme
-- setzt die Markierung zurück.
-- Zeitstempel in UTC, alle Tabellen InnoDB / utf8mb4.

SET NAMES utf8mb4;

ALTER TABLE tickets
    ADD COLUMN is_permanent_assignment TINYINT(1) NOT NULL DEFAULT 0 AFTER assignee_user_id,
    ADD COLUMN permanent_assigned_at TIMESTAMP NULL DEFAULT NULL AFTER is_permanent_assignment;
