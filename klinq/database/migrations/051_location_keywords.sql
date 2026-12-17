-- 051_location_keywords.sql – optionale Stichworte für Standorte
-- Standorte können kommagetrennte Stichworte tragen, nach denen die Standortsuche
-- (u. a. im Asset-Formular) zusätzlich sucht.
-- Zeitstempel in UTC, alle Tabellen InnoDB / utf8mb4.

SET NAMES utf8mb4;

ALTER TABLE locations
    ADD COLUMN keywords VARCHAR(500) NULL DEFAULT NULL AFTER code;
