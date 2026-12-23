<?php
namespace assignfeedback_ai;

defined('MOODLE_INTERNAL') || die();

/**
 * Ce qu'une archive ou un document Word contient et que l'extracteur n'a pas lu.
 *
 * Sans cette liste, l'IA conclurait qu'un document est absent alors qu'il est
 * seulement dans un format qu'elle ne reçoit pas.
 *
 * @package assignfeedback_ai
 */
class unread {

    /** Noms cités pour une archive ; les suivants sont seulement comptés. */
    const MAX_NAMES = 15;
    /** Entrées examinées dans une archive. */
    const MAX_ENTRIES = 5000;

    /** Produits de compilation et réglages d'éditeur : leur absence ne prive l'IA de rien. */
    const IGNORED = '/(?:^|\/)\.[^\/]+$|\.(?:exe|dll|o|obj|a|lib|so|dylib|class|jar|war|pyc|pyo|pdb|ilk|idb|suo|user|bin|hex|elf|map|d|log|tmp|bak|lock|min\.js)$/i';

    /** Images d'un document Word. */
    const PICTURES = '/^word\/media\/[^\/]+\.(?:png|jpe?g|gif|bmp|webp|tiff?|emf|wmf|svg)$/i';

    /**
     * @param \stored_file $file   fichier remis, lu au moins en partie
     * @param string       $text   texte qui en a été tiré
     * @param array[]      $images images qui en ont été tirées {source, data_url}
     * @return string[] noms à signaler
     */
    public static function inside($file, $text, array $images): array {
        global $CFG;
        $name = $file->get_filename();
        $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, array('zip', 'docx'), true) || !class_exists('ZipArchive')) {
            return array();
        }
        $tmp = tempnam($CFG->tempdir, 'aifb_');
        $zip = new \ZipArchive();
        try {
            $file->copy_content_to($tmp);
            if ($zip->open($tmp) !== true) {
                return array();
            }
            // Les noms seulement : rien n'est décompressé.
            $entries = array();
            for ($i = 0; $i < min($zip->numFiles, self::MAX_ENTRIES); $i++) {
                $entries[] = (string)$zip->getNameIndex($i);
            }
            $zip->close();
        } finally {
            @unlink($tmp);
        }
        return ($ext === 'docx') ? self::pictures($name, $entries)
            : self::entries($name, $entries, $text, array_column($images, 'source'));
    }

    /** Seul le texte d'un document Word est lu. */
    private static function pictures($name, array $entries): array {
        $count = count(preg_grep(self::PICTURES, $entries));
        return $count ? array(get_string('unreadpictures', 'assignfeedback_ai',
            (object)array('file' => $name, 'count' => $count))) : array();
    }

    private static function entries($name, array $entries, $text, array $sources): array {
        $missing = array();
        foreach ($entries as $entry) {
            if (\local_aifeedback\content_extractor::should_skip_zip_entry($entry) || preg_match(self::IGNORED, $entry)) {
                continue;
            }
            // L'extracteur annonce chaque texte par le nom de l'entrée, et chaque image par sa source.
            $at = strpos("\n" . $text, "\n--- " . $entry . " ---\n");
            if ($at !== false && strpos($text, '[Document non lu', $at) !== $at + strlen('--- ' . $entry . " ---\n")) {
                continue;
            }
            foreach ($sources as $source) {
                if (strpos($source, $name . '/' . $entry) === 0) {
                    continue 2;
                }
            }
            $missing[] = $name . '/' . fix_utf8($entry);
        }
        $more = count($missing) - self::MAX_NAMES;
        if ($more > 0) {
            $missing   = array_slice($missing, 0, self::MAX_NAMES);
            $missing[] = get_string('unreadmore', 'assignfeedback_ai', (object)array('file' => $name, 'count' => $more));
        }
        return $missing;
    }
}
