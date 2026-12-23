<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

use local_aifeedback\content_extractor;
use local_aifeedback\pdf_submission;

/**
 * Fige le travail d'un élève dans une archive propre à la correction : textes
 * en UTF-8, documents convertis en texte, inventaire du reste.
 *
 * Les archives reçues ne sont jamais extraites sur le disque : elles sont lues
 * entrée par entrée, avec des plafonds de nombre et de taille.
 */
class archive_builder {

    /** Fichiers inventoriés au plus. */
    const MAX_FILES = 5000;
    /** Texte conservé par fichier, et au total (octets). */
    const MAX_FILE  = 1048576;
    const MAX_TOTAL = 31457280;
    /** Document (PDF, DOCX) ou archive imbriquée (octets). */
    const MAX_DOCUMENT = 31457280;
    /** Notebook (octets) : les images de ses sorties en font l'essentiel. */
    const MAX_NOTEBOOK = 20971520;

    /** Dossiers générés, téléchargés ou propres à un outil : comptés, jamais lus. */
    const SKIPPED = array('.git', '.gradle', '.idea', '.mypy_cache', '.next', '.nuxt', '.pytest_cache', '.settings', '.svn',
        '.tox', '.venv', '.vs', '.vscode', '__macosx', '__pycache__', 'bower_components', 'build', 'cmakefiles', 'debug',
        'dist', 'env', 'node_modules', 'obj', 'pods', 'release', 'site-packages', 'target', 'vendor', 'venv', 'x64');

    /** @var \ZipArchive */
    private $zip;
    /** @var string */
    private $path;
    /** @var array chemin => {p, s, l, k} */
    private $files = array();
    /** @var array dossier ignoré => nombre de fichiers */
    private $skipped = array();
    /** @var int */
    private $total = 0;
    /** @var bool des fichiers ont été laissés de côté */
    private $truncated = false;
    /** @var array {generators, unreadable}, voir pdf_submission */
    public $pdfchecks = array();

    public function __construct(string $path) {
        $this->path = $path;
        $this->zip  = new \ZipArchive();
        if ($this->zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \moodle_exception('cannotfreeze', 'local_projectreview');
        }
    }

    /**
     * Ajoute le contenu d'une archive ZIP.
     *
     * @param string $path
     * @param string $prefix    dossier où la ranger ('' = racine)
     * @param bool   $striproot retirer le dossier unique qui contient tout
     * @param int    $depth     profondeur d'imbrication
     * @return bool faux si l'archive est illisible
     */
    public function add_zip(string $path, string $prefix = '', bool $striproot = true, int $depth = 0): bool {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return false;
        }
        $entries = array();
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = $stat ? self::clean_path($stat['name']) : '';
            if ($name !== '' && substr($stat['name'], -1) !== '/') {
                $entries[$i] = array($name, (int)$stat['size']);
            }
        }
        $root = $striproot ? self::common_root(array_column($entries, 0)) : '';
        foreach ($entries as $i => $entry) {
            list($name, $size) = $entry;
            $name = ($prefix !== '' ? $prefix . '/' : '') . substr($name, strlen($root));
            if ($this->skip($name) || $this->full()) {
                continue;
            }
            $this->add($name, $size, function($max) use ($zip, $i) {
                $stream = $zip->getStream($zip->getNameIndex($i));
                if (!$stream) {
                    return '';
                }
                // Lecture bornée : la taille annoncée par une archive piégée est fausse.
                $bytes = (string)stream_get_contents($stream, $max + 1);
                fclose($stream);
                return $bytes;
            }, $depth);
        }
        $zip->close();
        return true;
    }

    /** Ajoute un fichier remis tel quel. */
    public function add_file(string $path, string $name) {
        $name = self::clean_path($name);
        if (preg_match('/\.zip$/i', $name)) {
            if ($this->add_zip($path, preg_replace('/\.zip$/i', '', $name))) {
                return;
            }
        }
        if ($name === '' || $this->full()) {
            return;
        }
        $this->add($name, (int)filesize($path), function($max) use ($path) {
            return (string)file_get_contents($path, false, null, 0, $max + 1);
        }, 1);
    }

    /** Ajoute un texte déjà extrait. */
    public function add_text(string $name, string $text) {
        $this->store($name, strlen($text), $text, 'text');
    }

    /**
     * Termine l'archive.
     *
     * @param array $git historique du dépôt (github::normalize), vide sans dépôt
     */
    public function finish(array $git) {
        ksort($this->files, SORT_NATURAL | SORT_FLAG_CASE);
        arsort($this->skipped);
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        $this->zip->addFromString('manifest.json', json_encode(array('files' => array_values($this->files),
            'skipped' => $this->skipped, 'truncated' => $this->truncated,
            'generators' => array_values($this->pdfchecks['generators'] ?? array())), $flags));
        $this->zip->addFromString('git.json', json_encode($git, $flags));
        if (!$this->zip->close()) {
            throw new \moodle_exception('cannotfreeze', 'local_projectreview');
        }
    }

    public function is_empty(): bool {
        return !$this->files;
    }

    // =====================================================================

    /** @param callable $read reçoit un nombre d'octets, rend au plus un octet de plus */
    private function add(string $name, int $size, callable $read, int $depth) {
        global $CFG;

        $ext = \core_text::strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === 'zip' && $depth === 0 || in_array($ext, array('pdf', 'docx'), true)) {
            $bytes = $read(self::MAX_DOCUMENT);
            if (strlen($bytes) > self::MAX_DOCUMENT) {
                $this->store($name, $size, null, 'large');
                return;
            }
            $tmp = tempnam($CFG->tempdir, 'prdoc') . '.' . $ext;
            file_put_contents($tmp, $bytes);
            unset($bytes);
            try {
                if ($ext === 'zip') {
                    if (!$this->add_zip($tmp, preg_replace('/\.zip$/i', '', $name), true, $depth + 1)) {
                        $this->store($name, $size, null, 'binary');
                    }
                    return;
                }
                $images = array();
                $text = ($ext === 'pdf') ? pdf_submission::read($tmp, $name, $images, 0, $this->pdfchecks)
                    : content_extractor::read_docx_path($tmp);
            } catch (\Throwable $e) {
                debugging('local_projectreview: ' . $name . ' illisible — ' . $e->getMessage(), DEBUG_DEVELOPER);
                $text = '';
            } finally {
                @unlink($tmp);
                @unlink(substr($tmp, 0, -strlen($ext) - 1));
            }
            $this->store($name, $size, (trim((string)$text) === '') ? null : (string)$text, 'document');
            return;
        }

        $bytes = $read(($ext === 'ipynb') ? self::MAX_NOTEBOOK : self::MAX_FILE);
        if (strpos(substr($bytes, 0, 8000), "\0") !== false && !self::is_utf16($bytes)) {
            $this->store($name, $size, null, 'binary');
            return;
        }
        if ($ext === 'ipynb' && strlen($bytes) <= self::MAX_NOTEBOOK) {
            $bytes = self::notebook_text($bytes);
        }
        if (strlen($bytes) > self::MAX_FILE) {
            $this->store($name, $size, null, 'large');
            return;
        }
        $this->store($name, $size, $bytes, 'text');
    }

    /** @param string|null $text null : fichier seulement inventorié */
    private function store(string $name, int $size, ?string $text, string $kind) {
        if (isset($this->files[$name])) {
            return;
        }
        $lines = 0;
        if ($text !== null) {
            $text  = self::utf8($text);
            $lines = ($text === '') ? 0 : substr_count(rtrim($text, "\n"), "\n") + 1;
            if ($this->total + strlen($text) > self::MAX_TOTAL) {
                $this->truncated = true;
                $text = null;
                $kind = 'large';
            } else {
                $this->total += strlen($text);
                $this->zip->addFromString('files/' . $name, $text);
            }
        }
        $this->files[$name] = array('p' => $name, 's' => $size, 'l' => $lines, 'k' => $kind, 't' => ($text !== null) ? 1 : 0);
    }

    private function full(): bool {
        if (count($this->files) >= self::MAX_FILES) {
            $this->truncated = true;
            return true;
        }
        return false;
    }

    /** Fichier d'un dossier généré ou téléchargé ? Il est alors compté. */
    private function skip(string $name): bool {
        $parts = explode('/', $name);
        $file  = array_pop($parts);
        foreach ($parts as $i => $part) {
            if (in_array(\core_text::strtolower($part), self::SKIPPED, true)) {
                $dir = implode('/', array_slice($parts, 0, $i + 1));
                $this->skipped[$dir] = ($this->skipped[$dir] ?? 0) + 1;
                return true;
            }
        }
        return $file === '.DS_Store' || $file === 'Thumbs.db';
    }

    /** Chemin relatif normalisé, ou '' s'il sort de l'archive. */
    public static function clean_path(string $name): string {
        $name  = self::utf8(str_replace('\\', '/', $name));
        $parts = array();
        foreach (explode('/', $name) as $part) {
            if ($part === '..') {
                return '';
            }
            if ($part !== '' && $part !== '.') {
                $parts[] = preg_replace('/[\x00-\x1F\x7F]/', '', $part);
            }
        }
        return implode('/', $parts);
    }

    /** Dossier unique contenant tous les fichiers (« projet-main/ »), ou ''. */
    private static function common_root(array $names): string {
        $names = array_filter($names, function($name) {
            return strpos($name, '__MACOSX/') !== 0 && basename($name) !== '.DS_Store';
        });
        $first = $names ? strstr((string)reset($names), '/', true) : false;
        if ($first === false || $first === '') {
            return '';
        }
        foreach ($names as $name) {
            if (strpos($name, $first . '/') !== 0) {
                return '';
            }
        }
        return $first . '/';
    }

    private static function is_utf16(string $bytes): bool {
        return strncmp($bytes, "\xFF\xFE", 2) === 0 || strncmp($bytes, "\xFE\xFF", 2) === 0;
    }

    private static function utf8(string $text): string {
        if (self::is_utf16($text)) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-16');
        } else if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        if (strncmp($text, "\xEF\xBB\xBF", 3) === 0) {
            $text = substr($text, 3);
        }
        return str_replace(array("\r\n", "\r"), "\n", $text);
    }

    /** Cellules d'un notebook, sans les sorties ni les images encodées. */
    private static function notebook_text(string $json): string {
        $notebook = json_decode($json, true);
        if (!isset($notebook['cells']) || !is_array($notebook['cells'])) {
            return $json;
        }
        $out = array();
        foreach ($notebook['cells'] as $i => $cell) {
            $source = $cell['source'] ?? '';
            $out[]  = '### Cellule ' . ($i + 1) . ' (' . ($cell['cell_type'] ?? '?') . ")\n"
                . (is_array($source) ? implode('', $source) : (string)$source);
        }
        return implode("\n\n", $out) . "\n";
    }
}
