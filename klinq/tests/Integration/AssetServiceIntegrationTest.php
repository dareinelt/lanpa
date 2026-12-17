<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Controllers\AssetController;
use App\Core\Request;
use App\Exceptions\ConflictException;
use App\Exceptions\ForbiddenException;
use App\Exceptions\ValidationException;
use App\Repositories\AssetHistoryRepository;
use App\Repositories\AssetRepository;
use App\Repositories\AssetTypeRepository;
use App\Repositories\AuditLogRepository;
use App\Repositories\DocumentRepository;
use App\Repositories\EmployeeRepository;
use App\Security\CurrentUser;
use App\Services\AssetService;
use App\Services\InventoryNumberService;
use App\Services\SearchService;
use Tests\Support\DatabaseTestCase;

final class AssetServiceIntegrationTest extends DatabaseTestCase
{
    /** @param array<int,string> $groups */
    private function loginAs(string $role, array $groups = []): void
    {
        $this->c->get(CurrentUser::class)->login(['id' => 1, 'username' => 'tester', 'display_name' => 'Test User', 'role' => $role, 'groups' => $groups]);
    }

    private function typeId(string $code): string
    {
        return (string) $this->c->get(AssetTypeRepository::class)->findByCode($code)['id'];
    }

    /** @param array<string,mixed> $overrides */
    private function pcInput(array $overrides = []): array
    {
        return array_merge(['asset_type_id' => $this->typeId('PC'), 'article_id' => (string) $this->createPcArticle(), 'name' => 'Testgerät'], $overrides);
    }

    /** Artikel aus den Stammdaten (Pflichtfeld beim Anlegen); wird mit der Testtransaktion zurückgerollt. */
    private function createPcArticle(): int
    {
        return $this->articleIdFor('PC');
    }

    public function testSequenceIsPerPrefixAndYearAndCatchesUpWithManualNumbers(): void
    {
        $numbers = new InventoryNumberService($this->pdo, new \DateTimeImmutable('2026-05-01'));
        $this->assertSame('PC26001', $numbers->next('PC'));
        $this->assertSame('PC26002', $numbers->next('pc'));
        $this->assertSame('MD26001', $numbers->next('MD'));
        $this->assertSame('PC88001', $numbers->next('PC', true));

        // Manuell vergebene höhere Nummer im Bestand: Sequenz springt dahinter
        $this->loginAs('admin');
        $svc = $this->c->get(AssetService::class);
        $svc->create($this->pcInput(['is_legacy' => '1', 'inventory_number' => 'PC88010']));
        $this->assertSame('PC88011', $numbers->next('PC', true));

        // Jahreswechsel startet neu
        $next = new InventoryNumberService($this->pdo, new \DateTimeImmutable('2027-01-02'));
        $this->assertSame('PC27001', $next->next('PC'));
    }

    public function testLastReturnsPreviewWithoutAdvancingSequence(): void
    {
        $numbers = new InventoryNumberService($this->pdo, new \DateTimeImmutable('2026-05-01'));

        // Noch keine Nummer vergeben: kein Vorschlag
        $this->assertNull($numbers->last('PC'));

        $this->assertSame('PC26001', $numbers->next('PC'));
        // last() zeigt die zuletzt vergebene Nummer, verändert die Sequenz aber nicht
        $this->assertSame('PC26001', $numbers->last('PC'));
        $this->assertSame('PC26001', $numbers->last('PC'));
        $this->assertSame('PC26002', $numbers->next('PC'));
        $this->assertSame('PC26002', $numbers->last('PC'));
    }

    public function testPeekNextReturnsFollowingNumberWithoutAdvancingSequence(): void
    {
        $numbers = new InventoryNumberService($this->pdo, new \DateTimeImmutable('2026-05-01'));

        // Noch keine Nummer vergeben: die nächste wäre die erste
        $this->assertSame('PC26001', $numbers->peekNext('PC'));

        $this->assertSame('PC26001', $numbers->next('PC'));
        // peekNext() zeigt die nächste freie Nummer, verändert die Sequenz aber nicht
        $this->assertSame('PC26002', $numbers->peekNext('PC'));
        $this->assertSame('PC26002', $numbers->peekNext('PC'));
        $this->assertSame('PC26002', $numbers->next('PC'));
        $this->assertSame('PC26003', $numbers->peekNext('PC'));
    }

    public function testLastInventoryNumberEndpointReturnsPreviewForNewPrefixAndLegacy(): void
    {
        $controller = $this->c->get(AssetController::class);
        $yy = (new \DateTimeImmutable())->format('y');

        // Neues Präfix ohne bisherige Assets (z. B. Bildschirm, Drucker, Scanner): last_number=null, next_number=…001
        $resp = $controller->lastInventoryNumber(new Request(['REQUEST_METHOD' => 'GET'], ['prefix' => 'DR'], [], []));
        $this->assertSame(['last_number' => null, 'next_number' => 'DR' . $yy . '001'], json_decode($resp->content(), true));

        // Altbestand-Vorschau (Jahrescode 88) über optionales Query-Flag legacy=1
        $legacyResp = $controller->lastInventoryNumber(new Request(['REQUEST_METHOD' => 'GET'], ['prefix' => 'DR', 'legacy' => '1'], [], []));
        $this->assertSame(['last_number' => null, 'next_number' => 'DR88001'], json_decode($legacyResp->content(), true));

        $this->c->get(InventoryNumberService::class)->next('DR', true);
        $afterLegacy = $controller->lastInventoryNumber(new Request(['REQUEST_METHOD' => 'GET'], ['prefix' => 'DR', 'legacy' => '1'], [], []));
        $this->assertSame(['last_number' => 'DR88001', 'next_number' => 'DR88002'], json_decode($afterLegacy->content(), true));

        $stillNormal = $controller->lastInventoryNumber(new Request(['REQUEST_METHOD' => 'GET'], ['prefix' => 'DR'], [], []));
        $this->assertSame(['last_number' => null, 'next_number' => 'DR' . $yy . '001'], json_decode($stillNormal->content(), true));
    }

    public function testCreateAssignsNumberWritesHistoryAndDerivesStatus(): void
    {
        $this->loginAs('assetmanagement');
        $svc = $this->c->get(AssetService::class);
        $assets = $this->c->get(AssetRepository::class);
        $history = $this->c->get(AssetHistoryRepository::class);
        $employeeId = $this->c->get(EmployeeRepository::class)->create(['display_name' => 'Erika Muster', 'first_name' => 'Erika', 'last_name' => 'Muster']);

        $created = $svc->create($this->pcInput(['serial_number' => 'pf-3ab 12x', 'mac_address' => 'a1-b2-c3-d4-e5-f6', 'purchase_price' => '1.299,00']));
        $this->assertMatches('/^PC\d{5}$/', $created['inventory_number']);
        $row = $assets->find($created['id']);
        $this->assertSame('in_stock', $row['status_code']);
        $this->assertSame('PF3AB12X', $row['serial_number_normalized']);
        $this->assertSame('A1:B2:C3:D4:E5:F6', $row['mac_address']);
        $this->assertSame('1299.00', $row['purchase_price']);
        $this->assertSame('Test User', $history->forAsset($created['id'])[0]['actor_name']);

        // Mitarbeiter zugeordnet ⇒ automatisch „Ausgegeben“
        $issued = $svc->create($this->pcInput(['employee_id' => (string) $employeeId]));
        $this->assertSame('issued', $assets->find($issued['id'])['status_code']);
        $events = array_column($history->forAsset($issued['id']), 'event_type');
        $this->assertContains('created', $events);
        $this->assertContains('assignment_changed', $events);
    }

    public function testDuplicateSerialAndMacAreRejected(): void
    {
        $this->loginAs('admin');
        $svc = $this->c->get(AssetService::class);
        $svc->create($this->pcInput(['serial_number' => 'ABC123', 'mac_address' => '00:11:22:33:44:55']));

        $this->assertThrows(ValidationException::class, fn () => $svc->create($this->pcInput(['serial_number' => 'abc-123'])), 'Seriennummer');
        $this->assertThrows(ValidationException::class, fn () => $svc->create($this->pcInput(['mac_address' => '001122334455'])), 'MAC');
        // Gleiche Seriennummer bei anderem Assettyp ist erlaubt
        $svc->create(['asset_type_id' => $this->typeId('ZUB'), 'article_id' => (string) $this->articleIdFor('ZUB'), 'serial_number' => 'ABC123']);
    }

    public function testManualNumberMustMatchTypePrefixAndFormat(): void
    {
        $this->loginAs('admin');
        $svc = $this->c->get(AssetService::class);
        $this->assertThrows(ValidationException::class, fn () => $svc->create($this->pcInput(['is_legacy' => '1', 'inventory_number' => 'MD88001'])), 'Format');
        $this->assertThrows(ValidationException::class, fn () => $svc->create($this->pcInput(['is_legacy' => '1', 'inventory_number' => 'PC8801'])), 'Format');
        $created = $svc->create($this->pcInput(['is_legacy' => '1', 'inventory_number' => ' pc88123 ']));
        $this->assertSame('PC88123', $created['inventory_number']);
        $this->assertThrows(ValidationException::class, fn () => $svc->create($this->pcInput(['is_legacy' => '1', 'inventory_number' => 'PC88123'])), 'vergeben');
    }

    public function testUpdateRecordsDiffAndDetectsVersionConflict(): void
    {
        $this->loginAs('admin');
        $svc = $this->c->get(AssetService::class);
        $assets = $this->c->get(AssetRepository::class);
        $history = $this->c->get(AssetHistoryRepository::class);
        $id = $svc->create($this->pcInput(['name' => 'Alt']))['id'];
        $existing = $assets->find($id);

        $svc->update($id, $existing, ['article_id' => (string) $existing['article_id'], 'name' => 'Neu', 'version' => (string) $existing['version']]);
        $fresh = $assets->find($id);
        $this->assertSame('Neu', $fresh['name']);
        $this->assertSame((int) $existing['version'] + 1, (int) $fresh['version']);
        $change = array_values(array_filter($history->forAsset($id), static fn ($h) => $h['field'] === 'name'))[0];
        $this->assertSame('Alt', $change['old_value']);
        $this->assertSame('Neu', $change['new_value']);

        // Zweiter Bearbeiter mit veralteter Version
        $this->assertThrows(ConflictException::class, fn () => $svc->update($id, $existing, ['article_id' => (string) $existing['article_id'], 'name' => 'Konflikt', 'version' => (string) $existing['version']]));
        $this->assertSame('Neu', $assets->find($id)['name']);
    }

    public function testInventoryNumberIsEditableOnlyWithReason(): void
    {
        $this->loginAs('admin');
        $svc = $this->c->get(AssetService::class);
        $assets = $this->c->get(AssetRepository::class);
        $history = $this->c->get(AssetHistoryRepository::class);
        $articleId = $this->createPcArticle();
        $id = $svc->create($this->pcInput(['article_id' => (string) $articleId, 'is_legacy' => '1', 'inventory_number' => 'PC88001']))['id'];

        // Ohne Grund wird die Änderung abgewiesen
        $existing = $assets->find($id);
        $this->assertThrows(ValidationException::class, fn () => $svc->update($id, $existing, [
            'article_id' => (string) $articleId,
            'inventory_number' => 'PC88002',
            'version' => (string) $existing['version'],
        ]), 'Grund');
        $this->assertSame('PC88001', $assets->find($id)['inventory_number']);

        // Präfix des Assettyps und Format bleiben verbindlich
        $this->assertThrows(ValidationException::class, fn () => $svc->update($id, $existing, [
            'article_id' => (string) $articleId,
            'inventory_number' => 'MD88002',
            'inventory_number_reason' => 'Korrektur',
            'version' => (string) $existing['version'],
        ]), 'Format');
        $this->assertThrows(ValidationException::class, fn () => $svc->update($id, $existing, [
            'article_id' => (string) $articleId,
            'inventory_number' => 'PC8801',
            'inventory_number_reason' => 'Korrektur',
            'version' => (string) $existing['version'],
        ]), 'Format');

        // Mit Grund: normalisiert gespeichert und in Historie + Audit dokumentiert
        $svc->update($id, $existing, [
            'article_id' => (string) $articleId,
            'inventory_number' => ' pc88002 ',
            'inventory_number_reason' => 'Etikett falsch bedruckt',
            'version' => (string) $existing['version'],
        ]);
        $fresh = $assets->find($id);
        $this->assertSame('PC88002', $fresh['inventory_number']);
        $change = array_values(array_filter($history->forAsset($id), static fn ($h) => $h['event_type'] === 'inventory_number_changed'))[0];
        $this->assertSame('PC88001', $change['old_value']);
        $this->assertSame('PC88002', $change['new_value']);
        $this->assertSame('Etikett falsch bedruckt', $change['note']);
        $audit = array_values(array_filter(
            $this->c->get(AuditLogRepository::class)->forObject('asset', $id),
            static fn ($a) => $a['action'] === 'update'
        ));
        $this->assertSame('Etikett falsch bedruckt', json_decode((string) $audit[0]['new_data'], true)['inventory_number_reason']);

        // Bereits vergebene Nummer wird abgelehnt
        $other = $svc->create($this->pcInput(['article_id' => (string) $articleId, 'is_legacy' => '1', 'inventory_number' => 'PC88003']))['id'];
        $otherRow = $assets->find($other);
        $this->assertThrows(ValidationException::class, fn () => $svc->update($other, $otherRow, [
            'article_id' => (string) $articleId,
            'inventory_number' => 'PC88002',
            'inventory_number_reason' => 'Tausch',
            'version' => (string) $otherRow['version'],
        ]), 'vergeben');

        // Unveränderte Nummer benötigt keinen Grund
        $svc->update($id, $fresh, [
            'article_id' => (string) $articleId,
            'inventory_number' => 'PC88002',
            'name' => 'Umbenannt',
            'version' => (string) $fresh['version'],
        ]);
        $this->assertSame('Umbenannt', $assets->find($id)['name']);
        $this->assertCount(1, array_filter($history->forAsset($id), static fn ($h) => $h['event_type'] === 'inventory_number_changed'));
    }

    public function testStatusChangeClearsAssignmentAndRequiresRetirePermission(): void
    {
        $this->loginAs('admin');
        $svc = $this->c->get(AssetService::class);
        $assets = $this->c->get(AssetRepository::class);
        $employeeId = $this->c->get(EmployeeRepository::class)->create(['display_name' => 'Max Muster']);
        $id = $svc->create($this->pcInput(['employee_id' => (string) $employeeId, 'expected_return_at' => '2030-01-01']))['id'];
        $this->assertSame('issued', $assets->find($id)['status_code']);

        $svc->changeStatus($id, $assets->find($id), 'defective', 'Display gebrochen');
        $row = $assets->find($id);
        $this->assertSame('defective', $row['status_code']);
        $this->assertSame($employeeId, (int) $row['employee_id'], 'Defekt behält die Zuordnung');

        $svc->changeStatus($id, $row, 'in_stock');
        $row = $assets->find($id);
        $this->assertNull($row['employee_id']);
        $this->assertNull($row['expected_return_at']);

        $this->loginAs('readonly');
        $this->assertThrows(ForbiddenException::class, fn () => $svc->changeStatus($id, $row, 'retired'));
        $this->loginAs('assetmanagement');
        $svc->changeStatus($id, $row, 'retired');
        $this->assertSame('retired', $assets->find($id)['status_code']);
    }

    public function testDeleteRequiresPermissionAndRemovesAssetWithHistoryAndDocuments(): void
    {
        $this->loginAs('admin');
        $svc = $this->c->get(AssetService::class);
        $assets = $this->c->get(AssetRepository::class);
        $history = $this->c->get(AssetHistoryRepository::class);
        $documents = $this->c->get(DocumentRepository::class);
        $id = $svc->create($this->pcInput())['id'];
        $docId = $documents->create([
            'entity_type' => 'asset',
            'entity_id' => $id,
            'document_type' => 'other',
            'original_name' => 'beleg.txt',
            'stored_name' => '2026/01/00000000-0000-4000-8000-000000000001.txt',
            'mime_type' => 'text/plain',
            'size_bytes' => 5,
        ]);
        $this->assertNotNull($assets->find($id));
        $this->assertNotEmpty($history->forAsset($id));

        $this->loginAs('assetmanagement');
        $this->assertThrows(ForbiddenException::class, fn () => $svc->delete($id));

        $this->loginAs('assetmanagement', ['asset_loeschen']);
        $svc->delete($id);
        $this->assertNull($assets->find($id));
        $this->assertSame([], $history->forAsset($id));
        $this->assertNull($documents->find($docId));
        $audit = array_values(array_filter(
            $this->c->get(AuditLogRepository::class)->forObject('asset', $id),
            static fn ($a) => $a['action'] === 'delete'
        ));
        $this->assertCount(1, $audit);
    }

    public function testDeleteIsBlockedByMovementsAndLinkedTickets(): void
    {
        $this->loginAs('admin');
        $svc = $this->c->get(AssetService::class);
        $assets = $this->c->get(AssetRepository::class);
        $id = $svc->create($this->pcInput())['id'];

        $this->pdo->prepare("INSERT INTO movements (type, status, asset_id, movement_date) VALUES ('checkout', 'cancelled', ?, '2026-01-01')")->execute([$id]);
        $this->assertThrows(ValidationException::class, fn () => $svc->delete($id), 'Bewegungen');
        $this->assertNotNull($assets->find($id));

        $this->pdo->prepare('DELETE FROM movements WHERE asset_id = ?')->execute([$id]);
        $typeId = (int) $this->pdo->query('SELECT id FROM ticket_types ORDER BY id LIMIT 1')->fetchColumn();
        $statusId = (int) $this->pdo->query('SELECT id FROM ticket_statuses ORDER BY id LIMIT 1')->fetchColumn();
        $priorityId = (int) $this->pdo->query('SELECT id FROM ticket_priorities ORDER BY id LIMIT 1')->fetchColumn();
        $this->pdo->prepare('INSERT INTO tickets (number, subject, description, ticket_type_id, status_id, priority_id) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute(['HD-TEST-' . $id, 'Test', 'Test', $typeId, $statusId, $priorityId]);
        $ticketId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO ticket_assets (ticket_id, asset_id) VALUES (?, ?)')->execute([$ticketId, $id]);
        $this->assertThrows(ValidationException::class, fn () => $svc->delete($id), 'Tickets');
        $this->assertNotNull($assets->find($id));
    }

    public function testGlobalSearchFindsAssetsBySerialAndResolvesExactNumber(): void
    {
        $this->loginAs('admin');
        $svc = $this->c->get(AssetService::class);
        $created = $svc->create($this->pcInput(['serial_number' => 'XYZ-9876', 'name' => 'Suchgerät']));

        $search = $this->c->get(SearchService::class);
        $groups = array_column($search->search('xyz9876'), null, 'key');
        $found = array_filter($groups['assets']['items'], static fn ($i) => $i['url'] === '/assets/' . $created['id']);
        $this->assertCount(1, $found);
        $this->assertStringContains('SN XYZ-9876', array_values($found)[0]['meta']);

        $direct = $search->resolveDirect($created['inventory_number']);
        $this->assertSame('/assets/' . $created['id'], $direct);
    }

    public function testParentAssetCodeResolvesServerSidePreservesStockParentAndBlocksCycles(): void
    {
        $this->loginAs('admin');
        $svc = $this->c->get(AssetService::class);
        $assets = $this->c->get(AssetRepository::class);

        $notebook = $svc->create($this->pcInput(['name' => 'Hauptnotebook']));
        $dock = $svc->create([
            'asset_type_id' => $this->typeId('ZUB'),
            'article_id' => (string) $this->articleIdFor('ZUB'),
            'name' => 'USB-C Dock',
            'parent_asset_code' => $notebook['inventory_number'],
            'parent_asset_id' => '',
        ]);
        $this->assertSame((int) $notebook['id'], (int) $assets->find($dock['id'])['parent_asset_id']);

        // Übergeordneter Lagerartikel ohne Inventarnummer (#ID) bleibt beim Bearbeiten erhalten
        $childCable = $svc->create([
            'asset_type_id' => $this->typeId('ZUB'),
            'article_id' => (string) $this->articleIdFor('ZUB'),
            'name' => 'Netzteil zu Dock',
            'parent_asset_id' => (string) $dock['id'],
        ]);
        $cableRow = $assets->find($childCable['id']);
        $svc->update($childCable['id'], $cableRow, [
            'article_id' => (string) $cableRow['article_id'],
            'name' => 'Netzteil 100W zu Dock',
            'parent_asset_code' => '#' . $dock['id'],
            'parent_asset_id' => (string) $dock['id'],
            'version' => (string) $cableRow['version'],
        ]);
        $this->assertSame((int) $dock['id'], (int) $assets->find($childCable['id'])['parent_asset_id']);

        // Zyklus (Notebook unter eigenem Kind-Asset) und unbekannter Code werden abgewiesen
        $nbRow = $assets->find($notebook['id']);
        $this->assertThrows(ValidationException::class, fn () => $svc->update($notebook['id'], $nbRow, [
            'article_id' => (string) $nbRow['article_id'],
            'parent_asset_code' => '#' . $childCable['id'],
            'version' => (string) $nbRow['version'],
        ]), 'Zyklische');

        $this->assertThrows(ValidationException::class, fn () => $svc->create($this->pcInput([
            'parent_asset_code' => 'PC999999',
        ])), 'nicht gefunden');
    }

    public function testGlobalSearchRoutesConsumableArticleToConsumablesOverview(): void
    {
        $this->loginAs('admin');
        $mId = $this->c->get(\App\Services\ManufacturerService::class)->create(['name' => 'Suchtoner AG', 'is_active' => '1'], true);
        $this->c->get(\App\Services\ArticleService::class)->create([
            'manufacturer_id' => (string) $mId,
            'name' => 'Spezialtoner ZX-77',
            'article_number' => 'ZX-77-BLK',
            'is_active' => '1',
            'is_consumable' => '1',
            'stock_quantity' => '9',
        ], true);

        $groups = array_column($this->c->get(SearchService::class)->search('ZX-77'), null, 'key');
        $this->assertCount(1, $groups['articles']['items']);
        $hit = $groups['articles']['items'][0];
        $this->assertStringContains('Verbrauchsmaterial', $hit['meta']);
        $this->assertStringContains('9 Stk. Bestand', $hit['meta']);
        $this->assertStringContains('/consumables?', $hit['url']);
    }
}
