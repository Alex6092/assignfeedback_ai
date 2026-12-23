<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

/**
 * Lecture de l'archive figée d'une correction (voir archive_builder).
 */
class archive {

    /** @var \ZipArchive */
    private $zip;
    /** @var string|null copie temporaire à supprimer */
    private $tmp;
    /** @var array {files, skipped, truncated, generators} */
    private $manifest;
    /** @var array chemin => {p, s, l, k, t} */
    private $files = array();
    /** @var array|null */
    private $git = null;

    public function __construct(string $path, bool $temporary = false) {
        $this->tmp = $temporary ? $path : null;
        $this->zip = new \ZipArchive();
        if ($this->zip->open($path) !== true) {
            throw new \moodle_exception('cannotfreeze', 'local_projectreview');
        }
        $this->manifest = json_decode((string)$this->zip->getFromName('manifest.json'), true);
        foreach ($this->manifest['files'] as $file) {
            $this->files[$file['p']] = $file;
        }
    }

    public function __destruct() {
        @$this->zip->close();
        if ($this->tmp !== null) {
            @unlink($this->tmp);
        }
    }

    /** @return array[] chemin => {p, s (octets), l (lignes), k (text, document, binary, large), t (texte lisible)} */
    public function files(): array {
        return $this->files;
    }

    /** @return array dossier ignoré => nombre de fichiers */
    public function skipped(): array {
        return $this->manifest['skipped'];
    }

    public function truncated(): bool {
        return !empty($this->manifest['truncated']);
    }

    /** @return string[]|null générateurs reconnus dans les PDF, null si l'archive date d'avant leur enregistrement */
    public function generators(): ?array {
        return $this->manifest['generators'] ?? null;
    }

    /** Chemin exact d'un fichier désigné approximativement (casse, « ./ »), ou null. */
    public function resolve(string $path): ?string {
        $path = archive_builder::clean_path($path);
        if (isset($this->files[$path])) {
            return $path;
        }
        foreach ($this->files as $name => $file) {
            if (\core_text::strtolower($name) === \core_text::strtolower($path)) {
                return $name;
            }
        }
        return null;
    }

    /** Texte d'un fichier, ou null s'il n'est pas lisible. */
    public function text(string $path): ?string {
        if (empty($this->files[$path]['t'])) {
            return null;
        }
        $text = $this->zip->getFromName('files/' . $path);
        return ($text === false) ? null : $text;
    }

    /** @return array historique du dépôt (github::normalize), vide sans dépôt */
    public function git(): array {
        if ($this->git === null) {
            $this->git = (array)json_decode((string)$this->zip->getFromName('git.json'), true);
        }
        return $this->git;
    }

    /** Commit désigné par le début de son SHA, ou null. */
    public function commit(string $sha): ?array {
        $sha = strtolower(trim($sha));
        if (!preg_match('/^[0-9a-f]{6,40}$/', $sha)) {
            return null;
        }
        foreach ($this->git()['commits'] ?? array() as $commit) {
            if (strpos($commit['sha'], $sha) === 0) {
                return $commit;
            }
        }
        return null;
    }

    /** Ticket ou pull request, ou null. */
    public function ticket(int $number): ?array {
        foreach ($this->git()['tickets'] ?? array() as $ticket) {
            if ((int)$ticket['number'] === $number) {
                return $ticket;
            }
        }
        return null;
    }
}
