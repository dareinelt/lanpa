<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Config;
use App\Services\Helpdesk\Mail\SmtpTransport;
use App\Services\Helpdesk\TicketNotificationService;
use Tests\Support\TestCase;

/**
 * Schließungsbenachrichtigung & Inline-Grafiken im SMTP-Versand:
 *  - Das Feld „Lösung“ (inkl. Screenshots und anderer Grafiken) wird immer mitgesendet.
 *  - Eingebettete Data-URI-Grafiken werden als `multipart/related` mit `cid:`-Referenz
 *    und `Content-Disposition: inline` verpackt.
 */
final class SmtpTransportTest extends TestCase
{
    /** Minimal gültiges 1×1-PNG (Base64). */
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    /** Minimal gültiges 1×1-GIF (Base64). */
    private const GIF_BASE64 = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    private function transport(): SmtpTransport
    {
        return new SmtpTransport(Config::fromArray(['app' => ['url' => 'https://klinq.example.test']]));
    }

    /** @return array<string,mixed> */
    private function options(): array
    {
        return [
            'from_address' => 'helpdesk@example.test',
            'from_name' => 'Help Desk',
        ];
    }

    /** @return array<string,mixed> */
    private function sampleTicket(string $resolution): array
    {
        return [
            'id' => 42,
            'number' => 'HD-2026-000042',
            'subject' => 'Drucker reagiert nicht',
            'status_name' => 'Geschlossen',
            'priority_name' => 'Normal',
            'created_at' => '2026-05-01 08:00:00',
            'closed_at' => '2026-05-01 09:30:00',
            'close_reason' => 'Warteschlange geleert',
            'error_origin' => 'Software',
            'resolution' => $resolution,
        ];
    }

    public function testBuildMessageWithoutInlineImagesKeepsPlainMultipartAlternative(): void
    {
        $raw = $this->transport()->buildMessage(
            $this->options(),
            'max@example.test',
            'Ticket geschlossen',
            '<p>Guten Tag</p><p>Problem behoben.</p>'
        );

        $this->assertStringContains('Content-Type: multipart/alternative;', $raw);
        $this->assertFalse(str_contains($raw, 'multipart/related'));
        $this->assertFalse(str_contains($raw, 'Content-ID:'));
    }

    public function testBuildMessageExtractsScreenshotsAndGraphicsAsInlineCidParts(): void
    {
        $html = '<p>Siehe Grafik:</p>'
            . '<img src="data:image/png;base64,' . self::PNG_BASE64 . '" alt="Screenshot">'
            . '<img src="data:image/gif;base64,' . self::GIF_BASE64 . '" alt="Diagramm">'
            // Doppeltes Bild soll dieselbe Content-ID teilen, statt zweimal angehängt zu werden.
            . '<img src="data:image/png;base64,' . self::PNG_BASE64 . '" alt="Wiederholung">';

        $raw = $this->transport()->buildMessage($this->options(), 'max@example.test', 'Ticket geschlossen', $html);

        $this->assertStringContains('Content-Type: multipart/alternative;', $raw);
        $this->assertStringContains('Content-Type: multipart/related; type="text/html";', $raw);
        $this->assertStringContains('Content-Type: image/png; name="grafik-1.png"', $raw);
        $this->assertStringContains('Content-Disposition: inline; filename="grafik-1.png"', $raw);
        $this->assertStringContains('Content-Type: image/gif; name="grafik-2.gif"', $raw);
        $this->assertStringContains('Content-Disposition: inline; filename="grafik-2.gif"', $raw);
        $this->assertSame(2, substr_count($raw, 'Content-Disposition: inline;'), 'Doppelte Grafik wird dedupliziert.');

        // Beide Content-IDs müssen exakt als cid:-Verweis im dekodierten HTML vorkommen.
        $this->assertSame(2, preg_match_all('/^Content-ID: <([^>]+)>/m', $raw, $cids));
        $decodedHtml = $this->decodePart($raw, 'text/html');
        $this->assertFalse(str_contains($decodedHtml, 'data:image/'), 'Im HTML-Teil stehen nur noch cid:-Verweise.');
        $this->assertSame(2, substr_count($decodedHtml, 'src="cid:' . $cids[1][0] . '"'));
        $this->assertSame(1, substr_count($decodedHtml, 'src="cid:' . $cids[1][1] . '"'));

        // Die eingebetteten Binärdaten bleiben unverändert.
        $this->assertSame(base64_decode(self::PNG_BASE64, true), $this->decodePart($raw, 'image/png'));
        $this->assertSame(base64_decode(self::GIF_BASE64, true), $this->decodePart($raw, 'image/gif'));

        // Der Klartext-Teil behält den Alternativtext als Platzhalter.
        $decodedPlain = $this->decodePart($raw, 'text/plain');
        $this->assertStringContains('[Screenshot]', $decodedPlain);
        $this->assertStringContains('[Diagramm]', $decodedPlain);
    }

    public function testBuildMessageCombinesInlineImagesAndFileAttachments(): void
    {
        $raw = $this->transport()->buildMessage(
            $this->options(),
            'max@example.test',
            'Ticket mit Anhang',
            '<p>Anleitung:</p><img src="data:image/png;base64,' . self::PNG_BASE64 . '" alt="Bild">',
            [['filename' => 'bericht.pdf', 'mime_type' => 'application/pdf', 'content' => '%PDF-1.4']]
        );

        $this->assertStringContains('Content-Type: multipart/mixed;', $raw);
        $this->assertStringContains('Content-Type: multipart/alternative;', $raw);
        $this->assertStringContains('Content-Type: multipart/related; type="text/html";', $raw);
        $this->assertStringContains('Content-Disposition: inline; filename="grafik-1.png"', $raw);
        $this->assertStringContains('Content-Disposition: attachment; filename="bericht.pdf"', $raw);
    }

    public function testBuildMessageIgnoresInvalidBase64AndSvg(): void
    {
        $svg = base64_encode('<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        $html = '<img src="data:image/svg+xml;base64,' . $svg . '"><img src="data:image/png;base64,%%%nicht-gültig%%%">';

        $raw = $this->transport()->buildMessage($this->options(), 'max@example.test', 'Test', $html);

        $this->assertFalse(str_contains($raw, 'multipart/related'));
        $this->assertFalse(str_contains($raw, 'Content-ID:'));
    }

    public function testCloseNotificationAlwaysIncludesResolutionWithGraphics(): void
    {
        $resolution = "Drucker neu eingebunden:\n![Screenshot](data:image/png;base64," . self::PNG_BASE64 . ")\n![Schema](data:image/gif;base64," . self::GIF_BASE64 . ')';
        $ticket = $this->sampleTicket($resolution);

        // 1. Vorlage mit {loesung}: Inhalt erscheint an der Platzhalterstelle (ohne Duplikat).
        $withPlaceholder = TicketNotificationService::renderCloseNotification(
            $ticket,
            'Max Melder',
            "Guten Tag {name},\n\nLösung:\n{loesung}",
            'https://klinq.example.test',
            'Muster GmbH'
        );
        $this->assertSame(1, substr_count($withPlaceholder, 'Drucker neu eingebunden:'));
        $this->assertStringContains('data:image/png;base64,' . self::PNG_BASE64, $withPlaceholder);
        $this->assertStringContains('data:image/gif;base64,' . self::GIF_BASE64, $withPlaceholder);

        // 2. Vorlage ohne {loesung}: Lösung (inkl. Grafiken) wird trotzdem angehängt.
        $withoutPlaceholder = TicketNotificationService::renderCloseNotification(
            $ticket,
            'Max Melder',
            "Guten Tag {name},\n\nIhr Ticket {ticketnummer} wurde geschlossen.",
            'https://klinq.example.test',
            'Muster GmbH'
        );
        $this->assertStringContains('<p><strong>Lösung:</strong><br>Drucker neu eingebunden:<br>', $withoutPlaceholder);
        $this->assertStringContains('data:image/png;base64,' . self::PNG_BASE64, $withoutPlaceholder);
        $this->assertStringContains('data:image/gif;base64,' . self::GIF_BASE64, $withoutPlaceholder);

        // 3. Leere Vorlage (Rückfall): allgemeine Schließungsmeldung enthält ebenfalls die Lösung inkl. Grafiken.
        $fallback = TicketNotificationService::renderCloseNotification($ticket, '', '', 'https://klinq.example.test', 'Muster GmbH');
        $this->assertStringContains('Ihr Ticket wurde geschlossen.', $fallback);
        $this->assertStringContains('<p><strong>Lösung:</strong><br>Drucker neu eingebunden:<br>', $fallback);
        $this->assertStringContains('data:image/png;base64,' . self::PNG_BASE64, $fallback);

        // 4. Durchgängig über SmtpTransport: Grafiken landen als cid:-Inline-Teile in der MIME-Nachricht.
        $mime = $this->transport()->buildMessage($this->options(), 'max@example.test', 'Ticket geschlossen', $withoutPlaceholder);
        $this->assertStringContains('Content-Type: multipart/related; type="text/html";', $mime);
        $this->assertStringContains('Content-Type: image/png; name="grafik-1.png"', $mime);
        $this->assertStringContains('Content-Type: image/gif; name="grafik-2.gif"', $mime);
        $this->assertStringContains('Drucker neu eingebunden:', $this->decodePart($mime, 'text/html'));
    }

    /** Dekodiert den ersten Base64-MIME-Teil mit dem angegebenen Content-Type. */
    private function decodePart(string $raw, string $contentType): string
    {
        $pattern = '/Content-Type: ' . preg_quote($contentType, '/') . '[^\r\n]*\r\n(?:[^\r\n]+\r\n)*?\r\n([A-Za-z0-9+\/=\r\n]+?)\r\n--/i';
        $this->assertSame(1, preg_match($pattern, $raw, $match), 'MIME-Teil fehlt: ' . $contentType);
        $decoded = base64_decode(preg_replace('/\s+/', '', $match[1]) ?? '', true);
        $this->assertTrue(is_string($decoded), 'Base64-Dekodierung fehlgeschlagen: ' . $contentType);

        return (string) $decoded;
    }
}
