-- 052_permission_group_asset_delete.sql – Berechtigungsgruppe „Darf Assets löschen“
-- Gibt assets.delete nur über die Rolle Administrator oder diese Gruppe frei.
-- Idempotent; vorhandene Bezeichnungen bleiben unverändert.

SET NAMES utf8mb4;

INSERT INTO permission_groups (name, label) VALUES
    ('asset_loeschen', 'Darf Assets löschen')
ON DUPLICATE KEY UPDATE name = name;
