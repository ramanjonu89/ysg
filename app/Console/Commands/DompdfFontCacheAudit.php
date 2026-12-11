<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Audits the dompdf font directories for unexpected .php files.
 *
 * dompdf <= 1.2.0 cached fonts downloaded through an @font-face rule while
 * keeping the extension of the remote file, so a crafted ".php" font was
 * written into the font cache and executed if that folder was web-served
 * (CVE-2022-28368, CVE-2022-41343). The library is now on 2.0.8 and writes
 * only .ttf, but any file dropped before the upgrade stays on disk, so the
 * folders still have to be inspected once per environment.
 *
 *   php artisan dompdf:audit-font-cache
 *
 * Exit code 0 = clean, 1 = something needs a human look.
 */
class DompdfFontCacheAudit extends Command
{
    /**
     * @var string
     */
    protected $signature = 'dompdf:audit-font-cache {--path=* : Extra directory to scan}';

    /**
     * @var string
     */
    protected $description = 'Scan the dompdf font directories for unexpected .php files left behind by CVE-2022-28368';

    /**
     * Font metrics caches that dompdf 0.8.x wrote itself. dompdf 2.x stores
     * metrics as .json instead, so on an upgraded install every one of these
     * is a leftover from before the upgrade and can be deleted once it has
     * been confirmed to be a plain metrics array. Anything else ending in
     * .php inside a font folder is unexpected.
     *
     * @var array<string>
     */
    protected $allowedPhpPatterns = [
        '/\.(afm|ufm)\.php$/',
        '/^dompdf_font_family_cache(\.dist)?\.php$/',
    ];

    /**
     * Tokens that have no business being in a font metrics cache.
     *
     * @var array<string>
     */
    protected $suspiciousTokens = [
        'eval', 'assert', 'system', 'exec', 'shell_exec', 'passthru', 'popen',
        'proc_open', 'base64_decode', 'gzinflate', 'str_rot13', 'create_function',
        'file_put_contents', 'preg_replace', 'include', 'require', '$_GET',
        '$_POST', '$_REQUEST', '$_COOKIE', '$_FILES', '$GLOBALS',
    ];

    public function handle(): int
    {
        $findings = 0;

        foreach ($this->directories() as $label => $dir) {
            $this->line('');
            $this->info($label . ': ' . $dir);

            if (! is_dir($dir)) {
                $this->line('  directory does not exist - nothing to scan');
                continue;
            }

            $findings += $this->reportWebExposure($dir);
            $findings += $this->scan($dir);
        }

        $this->line('');

        if ($findings > 0) {
            $this->error($findings . ' item(s) need review. Do NOT delete anything before capturing the file and its mtime.');
            return 1;
        }

        $this->info('Clean: no unexpected .php files and no web-exposed font directory.');
        $this->line('Note: dompdf 2.x caches font metrics as .json, so any remaining');
        $this->line('*.afm.php / *.ufm.php are pre-upgrade leftovers and are safe to delete.');
        return 0;
    }

    /**
     * Every directory dompdf may have written a font into: the configured
     * ones, the library default that older configs fell back to, and anything
     * passed on the command line.
     *
     * @return array<string, string>
     */
    protected function directories(): array
    {
        $dirs = [
            'Configured font_dir'   => config('dompdf.options.font_dir'),
            'Configured font_cache' => config('dompdf.options.font_cache'),
            'dompdf library default (pre-upgrade fallback)' => base_path('vendor/dompdf/dompdf/lib/fonts'),
        ];

        foreach ((array) $this->option('path') as $i => $path) {
            $dirs['Extra path #' . ($i + 1)] = $path;
        }

        $resolved = [];

        foreach ($dirs as $label => $dir) {
            if (! $dir) {
                continue;
            }

            $real = realpath($dir) ?: $dir;

            // Two config keys usually point at the same folder; scan it once.
            if (in_array($real, $resolved, true)) {
                continue;
            }

            $resolved[$label] = $real;
        }

        return $resolved;
    }

    /**
     * A font directory under the document root is the condition that turns a
     * dropped .php font into remote code execution.
     */
    protected function reportWebExposure(string $dir): int
    {
        $public = realpath(public_path());

        if ($public && strpos($dir, $public . DIRECTORY_SEPARATOR) === 0) {
            $this->error('  WEB-EXPOSED: this directory sits inside the document root and is reachable over HTTP.');
            return 1;
        }

        $this->line('  not inside the document root');
        return 0;
    }

    protected function scan(string $dir): int
    {
        $findings = 0;
        $checked = 0;

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $checked++;

            if (strtolower($file->getExtension()) !== 'php') {
                continue;
            }

            $findings += $this->inspectPhpFile($file);
        }

        $this->line('  ' . $checked . ' file(s) scanned');

        return $findings;
    }

    protected function inspectPhpFile(\SplFileInfo $file): int
    {
        $name = $file->getFilename();
        $reasons = [];

        if (! $this->isExpectedCacheName($name)) {
            $reasons[] = 'filename is not a dompdf font metrics cache';
        }

        $contents = (string) file_get_contents($file->getPathname());

        // The CVE-2022-28368 payload is a real font file with its .php
        // extension preserved, so it starts with a font magic number.
        if ($this->looksLikeFontBinary($contents)) {
            $reasons[] = 'contents start with a font file header, which is the CVE-2022-28368 payload shape';
        }

        // Only the per-font metrics caches have a guaranteed shape. dompdf's
        // own dompdf_font_family_cache.php opens with a variable assignment,
        // so it would fail this check while being perfectly legitimate.
        if (preg_match('/\\.(afm|ufm)\\.php$/', $name)
            && strpos($contents, '<?php return') !== 0
            && strpos($contents, "<?php\nreturn") !== 0
        ) {
            $reasons[] = 'does not begin with "<?php return" like a genuine metrics cache';
        }

        foreach ($this->suspiciousTokens as $token) {
            if (stripos($contents, $token) !== false) {
                $reasons[] = 'contains "' . $token . '"';
            }
        }

        if (empty($reasons)) {
            return 0;
        }

        $this->warn('  SUSPECT: ' . $file->getPathname());
        $this->line('    size: ' . $file->getSize() . ' bytes, modified: ' . date('Y-m-d H:i:s', $file->getMTime()));

        foreach (array_unique($reasons) as $reason) {
            $this->line('    - ' . $reason);
        }

        return 1;
    }

    protected function isExpectedCacheName(string $name): bool
    {
        foreach ($this->allowedPhpPatterns as $pattern) {
            if (preg_match($pattern, $name)) {
                return true;
            }
        }

        return false;
    }

    protected function looksLikeFontBinary(string $contents): bool
    {
        $magics = [
            "\x00\x01\x00\x00", // TrueType
            'OTTO',             // OpenType with CFF outlines
            'true',             // TrueType (legacy Apple)
            'ttcf',             // TrueType collection
            'wOFF',             // WOFF
            'wOF2',             // WOFF2
            "\x01\x00\x00\x00", // some bare CFF / Type1 wrappers
        ];

        foreach ($magics as $magic) {
            if (strncmp($contents, $magic, strlen($magic)) === 0) {
                return true;
            }
        }

        return false;
    }
}
