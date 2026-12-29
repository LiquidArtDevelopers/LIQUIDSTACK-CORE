<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\SchoolDocuments;

use App\Core\Http\UploadedFile;
use App\Core\WebAdmin\Http\WebAdminUi as Ui;
use InvalidArgumentException;

/** Restrict publications to passive PDF exports from trusted school editors. */
final class SchoolPdf
{
    public const LIMIT = 5 * 1024 * 1024;

    public static function fromUpload(UploadedFile $file): string
    {
        if ($file->size() > self::LIMIT) {
            throw new InvalidArgumentException(Ui::text('El PDF debe ocupar como máximo 5 MiB.', 'PDFak 5 MiB izan ditzake gehienez.'));
        }
        $bytes = file_get_contents($file->temporaryPath(), false, null, 0, self::LIMIT + 1);
        if (!is_string($bytes) || strlen($bytes) !== $file->size()
            || (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== 'application/pdf'
            || !preg_match('/\A%PDF-(?:1\.[0-7]|2\.0)[\r\n]/', $bytes)
            || !preg_match('/startxref\s+([0-9]{1,9})\s+%%EOF\s*\z/D', $bytes, $match)
            || !preg_match('/\A(?:xref\b|[0-9]+\s+[0-9]+\s+obj\b)/', substr($bytes, (int) $match[1], 48))
            || !preg_match('~/Root\s+[0-9]+\s+[0-9]+\s+R\b~', $bytes)
            || !preg_match('~/Type\s*/Catalog\b~', $bytes)
            || !preg_match('~/Type\s*/Page\b~', $bytes)) {
            throw new InvalidArgumentException(Ui::text('Selecciona un documento PDF completo y legible. Si es necesario, vuelve a exportarlo como PDF para impresión.', 'Hautatu PDF oso eta irakurgarri bat. Behar izanez gero, esportatu berriro inprimatzeko PDF gisa.'));
        }

        // PDF names can escape their bytes with #XX. Permit the signed C2PA manifest in school exports.
        $names = preg_replace_callback('/#([0-9a-f]{2})/i', static fn(array $m): string => chr(hexdec($m[1])), $bytes);
        if ($names === null
            || preg_match('~/(?:JavaScript|JS|AA|OpenAction|Launch|RichMedia|XFA|AcroForm|SubmitForm|ImportData|GoToR|Encrypt|Movie|Sound|FileAttachment|ObjStm)\b~i', $names) !== 0
            || preg_match('~/EmbeddedFile\b(?!\s*/Subtype\s*/application/c2pa\b)~i', $names) !== 0
            || str_contains($bytes, '<?php') || str_contains($bytes, '<?=')) {
            throw new InvalidArgumentException(Ui::text('Utiliza un PDF para impresión, sin formularios, acciones, adjuntos ni contraseña.', 'Erabili inprimatzeko PDF bat, formulariorik, ekintzarik, eranskinik eta pasahitzik gabe.'));
        }
        return $bytes;
    }
}
