<?php

namespace App\Services\Documents;

use Barryvdh\DomPDF\Facade\Pdf;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Convierte un Word a PDF. Si el servidor tiene LibreOffice (LIBREOFFICE_BINARY o "soffice" en el PATH) lo usa,
 * porque reproduce el Word con más fidelidad; si no, usa el convertidor propio ({@see DocxHtml}) con dompdf,
 * que no necesita nada instalado.
 */
class DocxPdfConverter
{
    /** @return array{pdf: string, engine: string} */
    public function convert(string $docx): array
    {
        $source = tempnam(sys_get_temp_dir(), 'docx');
        $docxPath = $source.'.docx';
        rename($source, $docxPath);
        file_put_contents($docxPath, $docx);

        try {
            if ($binary = $this->libreOffice()) {
                try {
                    return ['pdf' => $this->withLibreOffice($binary, $docxPath), 'engine' => 'libreoffice'];
                } catch (\Throwable $e) {
                    // Si LibreOffice falla, el convertidor propio sigue funcionando
                    report($e);
                }
            }

            $html = app(DocxHtml::class)->render($docxPath);

            return ['pdf' => Pdf::loadHTML($html)->setPaper('letter')->output(), 'engine' => 'interno'];
        } finally {
            @unlink($docxPath);
        }
    }

    public function engine(): string
    {
        return $this->libreOffice() ? 'libreoffice' : 'interno';
    }

    private function libreOffice(): ?string
    {
        $configured = config('promas.libreoffice_binary');
        if ($configured) {
            return is_executable($configured) ? $configured : null;
        }
        foreach (['soffice', 'libreoffice'] as $name) {
            $finder = PHP_OS_FAMILY === 'Windows' ? ['where', $name] : ['which', $name];
            $process = new Process($finder);
            $process->run();
            if ($process->isSuccessful() && ($path = trim(strtok($process->getOutput(), "\n"))) !== '') {
                return $path;
            }
        }

        return null;
    }

    private function withLibreOffice(string $binary, string $docxPath): string
    {
        $outDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lo-'.bin2hex(random_bytes(4));
        @mkdir($outDir);
        // Perfil propio por conversión: dos conversiones a la vez no chocan
        $profile = 'file:///'.ltrim(str_replace('\\', '/', $outDir), '/').'/profile';

        $process = new Process([$binary, '-env:UserInstallation='.$profile, '--headless', '--convert-to', 'pdf', '--outdir', $outDir, $docxPath]);
        $process->setTimeout(120);
        $process->run();

        $pdfPath = $outDir.DIRECTORY_SEPARATOR.pathinfo($docxPath, PATHINFO_FILENAME).'.pdf';
        try {
            if (! $process->isSuccessful() || ! is_file($pdfPath)) {
                throw new RuntimeException('LibreOffice no pudo convertir el documento: '.trim($process->getErrorOutput()));
            }

            return (string) file_get_contents($pdfPath);
        } finally {
            @unlink($pdfPath);
            $this->removeDir($outDir);
        }
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
