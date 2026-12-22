<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

/**
 * Transforme la remise d'un élève en archive figée : dépôt GitHub dont le lien
 * est dans la remise, archives et fichiers remis, texte en ligne.
 */
class collector {

    /** Dossier des fichiers remis sur Moodle, quand le travail est un dépôt. */
    const SUBMITTED = 'remise_moodle';

    /** @var \assign */
    private $assign;
    /** @var int */
    private $userid;
    /** @var \stdClass|false */
    private $submission;
    /** @var string */
    private $onlinetext = '';
    /** @var \stored_file[] */
    private $files = array();

    public function __construct(\assign $assign, int $userid) {
        global $DB;
        $this->assign = $assign;
        $this->userid = $userid;
        $this->submission = $assign->get_instance()->teamsubmission
            ? $assign->get_group_submission($userid, 0, false) : $assign->get_user_submission($userid, false);
        if ($this->submission) {
            $online = $assign->get_submission_plugin_by_type('onlinetext');
            if ($online && $online->is_enabled()) {
                $this->onlinetext = (string)$DB->get_field('assignsubmission_onlinetext', 'onlinetext',
                    array('submission' => $this->submission->id));
            }
            $this->files = array_values(get_file_storage()->get_area_files($assign->get_context()->id,
                'assignsubmission_file', 'submission_files', $this->submission->id, 'filepath, filename', false));
        }
    }

    /** Empreinte de la remise : change dès que l'élève la modifie. */
    public function stamp(): string {
        $parts = array($this->submission ? (int)$this->submission->id : 0, sha1($this->onlinetext));
        foreach ($this->files as $file) {
            $parts[] = $file->get_filepath() . $file->get_filename() . $file->get_contenthash();
        }
        return sha1(json_encode($parts));
    }

    /** Dates utiles aux faits. */
    public function dates(): array {
        $flags = $this->assign->get_user_flags($this->userid, false);
        // Échéance de cet élève : dérogations, puis prolongation.
        $this->assign->update_effective_access($this->userid);
        $due = (int)$this->assign->get_instance($this->userid)->duedate;
        return array(
            'submitted' => $this->submission ? (int)$this->submission->timemodified : 0,
            'due'       => max($due, ($flags && $due) ? (int)$flags->extensionduedate : 0),
        );
    }

    /**
     * Dépôts cités dans la remise. Un lien peut aussi être remis dans un petit
     * fichier texte ; ailleurs (README, rapport), un lien peut désigner tout
     * autre chose que le travail de l'élève.
     *
     * @return array[] voir github::find_links
     */
    public function links(): array {
        $links = github::find_links($this->onlinetext);
        if (!$links) {
            foreach ($this->files as $file) {
                if ($file->get_filesize() < 5000 && preg_match('/\.(?:txt|url|webloc|md|html?)$/i', $file->get_filename())) {
                    $found = github::find_links($file->get_content());
                    if (count($found) === 1) {
                        $links = array_merge($links, $found);
                    }
                }
            }
        }
        return $links;
    }

    /**
     * Construit l'archive.
     *
     * @param string $path fichier à écrire
     * @return array {url, sha, ignored (autres dépôts cités), people, pdfchecks}
     * @throws github_exception|\moodle_exception
     */
    public function build(string $path): array {
        $links   = $this->links();
        $builder = new archive_builder($path);
        $git     = array();
        if ($links) {
            $github = new github($links[0]['owner'], $links[0]['repo'], $links[0]['branch'], github::configured_token());
            $zip    = $this->temporary();
            try {
                $git = $github->collect($zip);
                if (!$builder->add_zip($zip)) {
                    throw new github_exception('unavailable', $github->name(), 0, 'archive illisible');
                }
            } finally {
                @unlink($zip);
            }
        }

        $prefix = $git ? self::SUBMITTED . '/' : '';
        foreach ($this->files as $file) {
            $tmp = $this->temporary();
            try {
                $file->copy_content_to($tmp);
                $name = ltrim($file->get_filepath(), '/') . $file->get_filename();
                // Une seule archive remise : son contenu est le travail, sans dossier en plus.
                if (count($this->files) > 1 || $git || !preg_match('/\.zip$/i', $name) || !$builder->add_zip($tmp)) {
                    $builder->add_file($tmp, $prefix . $name);
                }
            } finally {
                @unlink($tmp);
            }
        }
        $text = trim(html_to_text($this->onlinetext, 0, false));
        // Le lien seul n'apprend rien de plus.
        if ($text !== '' && (!$git || \core_text::strlen($text) > 200)) {
            $builder->add_text($prefix . 'texte_en_ligne.txt', $text);
        }
        if ($builder->is_empty()) {
            throw new \moodle_exception('nothingtoread', 'local_projectreview');
        }
        $builder->finish($git);
        return array(
            'url'       => $git['repo']['url'] ?? '',
            'sha'       => $git['repo']['sha'] ?? '',
            'ignored'   => array_map(function($link) {
                return $link['owner'] . '/' . $link['repo'];
            }, array_slice($links, 1)),
            'people'    => $git['people'] ?? array(),
            'pdfchecks' => $builder->pdfchecks,
        );
    }

    private function temporary(): string {
        global $CFG;
        return tempnam($CFG->tempdir, 'project');
    }
}
