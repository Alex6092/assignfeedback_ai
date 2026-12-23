<?php
namespace local_aifeedback;

defined('MOODLE_INTERNAL') || die();

/**
 * Bornes de temps, de mémoire et de taille pour lire un fichier remis par un
 * élève. Un petit fichier peut se décompresser en plusieurs Go, ou occuper un
 * outil externe pendant des heures.
 */
class limits {

    /** Mémoire d'une commande externe (Ko), et taille d'un fichier qu'elle écrit (blocs de 512 octets). */
    const COMMAND_MEMORY = 2097152;
    const COMMAND_FILE   = 409600;
    /** Mémoire de PHP pour une tâche de fond, si le serveur n'en fixe aucune. */
    const TASK_MEMORY = 1536 * 1024 * 1024;

    /**
     * Lance un outil externe avec un délai, une mémoire et une sortie bornés.
     *
     * @param string[] $args    exécutable, puis arguments
     * @param int      $seconds
     * @param int      $max     octets lus de la sortie standard ; le reste est ignoré
     * @param bool     $errors  joindre la sortie d'erreur
     * @return array [code de sortie, sortie] ; 124 si le délai est dépassé
     */
    public static function run(array $args, int $seconds, int $max = 5000000, bool $errors = false): array {
        $windows = PHP_OS_FAMILY === 'Windows';
        $command = implode(' ', array_map('escapeshellarg', $args)) . ($errors ? ' 2>&1' : ($windows ? ' 2>NUL' : ' 2>/dev/null'));
        if (!$windows) {
            $command = 'ulimit -v ' . self::COMMAND_MEMORY . '; ulimit -f ' . self::COMMAND_FILE . '; exec timeout -k 5 '
                . max(1, $seconds) . ' ' . $command;
        }
        $pipe = popen($command, $windows ? 'rb' : 'r');
        if ($pipe === false) {
            return array(127, '');
        }
        $output = (string)stream_get_contents($pipe, $max + 1);
        $cut    = strlen($output) > $max;
        $status = pclose($pipe);
        // Sortie trop longue : la commande est arrêtée par la fermeture, ce n'est pas un échec.
        return array($cut ? 0 : $status, $cut ? substr($output, 0, $max) : $output);
    }

    /**
     * Entrée d'une archive, sans jamais décompresser plus de $max octets.
     *
     * @param \ZipArchive $zip
     * @param int|string  $entry numéro ou nom
     * @param int         $max
     * @param bool        $cut   true : rendre le début d'une entrée trop grosse ; false : la refuser
     * @return string|null null si elle est absente, illisible ou trop grosse
     */
    public static function zip_entry(\ZipArchive $zip, $entry, int $max, bool $cut = false): ?string {
        $index = is_int($entry) ? $entry : $zip->locateName($entry);
        $stat  = ($index === false) ? false : $zip->statIndex($index);
        if (!$stat || (!$cut && $stat['size'] > $max)) {
            return null;
        }
        $bytes = $zip->getFromIndex($index, min($max, max(1, (int)$stat['size'])));
        return ($bytes === false) ? null : $bytes;
    }

    /**
     * Texte en UTF-8, quel que soit l'encodage du fichier. Un caractère coupé à
     * la fin disparaît.
     */
    public static function utf8(string $bytes): string {
        if (strncmp($bytes, "\xEF\xBB\xBF", 3) === 0) {
            $bytes = substr($bytes, 3);
        } else if (strncmp($bytes, "\xFF\xFE", 2) === 0 || strncmp($bytes, "\xFE\xFF", 2) === 0) {
            $bytes = mb_convert_encoding(substr($bytes, 2, (strlen($bytes) - 2) & ~1), 'UTF-8',
                ($bytes[0] === "\xFF") ? 'UTF-16LE' : 'UTF-16BE');
        }
        for ($i = 0; $i < 4 && $i <= strlen($bytes); $i++) {
            $text = substr($bytes, 0, strlen($bytes) - $i);
            if (mb_check_encoding($text, 'UTF-8')) {
                return str_replace("\0", '', $text);
            }
        }
        return str_replace("\0", '', mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252'));
    }

    /** Texte coupé à $max octets au plus, sans couper un caractère. */
    public static function cut(string $text, int $max): string {
        return (strlen($text) <= $max) ? $text : mb_strcut($text, 0, $max, 'UTF-8');
    }

    /**
     * Exécute $work avec une limite de mémoire, même si PHP n'en a pas en ligne
     * de commande : au pire, une tâche échoue, pas le serveur.
     *
     * @return mixed ce que rend $work
     */
    public static function with_memory(callable $work) {
        $before = (string)ini_get('memory_limit');
        $capped = trim($before) === '-1' && @ini_set('memory_limit', (string)self::TASK_MEMORY) !== false;
        try {
            return $work();
        } finally {
            if ($capped) {
                ini_set('memory_limit', $before);
            }
        }
    }
}
