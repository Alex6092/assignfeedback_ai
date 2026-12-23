<?php
namespace local_aibridge;

defined('MOODLE_INTERNAL') || die();

/**
 * Masquage des secrets dans tout ce que le pont renvoie.
 *
 * Une clé est masquée quand son nom contient un mot de passe ou un secret
 * (quizpassword, clientsecret), ou quand il finit par pass, salt, token ou key
 * (moderatorpass, servicesalt, api_key). Les drapeaux et les seuils de note
 * restent lisibles (apikey_override, usepassword, sessioncode, gradepass). Une
 * valeur vide est renvoyée telle quelle, pour qu'on sache que rien n'est
 * réglé ; sinon elle est remplacée par MASK.
 */
class redactor {

    /** Valeur renvoyée à la place d'un secret renseigné. */
    const MASK = '[masqué]';

    /** Noms de secrets : apikey, api_key, clientsecret, seb_quitpassword, viewerpass, tavilykey... */
    const PATTERN = '/password|passwd|passphrase|secret|(^|_)[a-z]*(pass|salt|token|key)$/i';
    /** Noms ressemblants qui n'en sont pas : drapeaux, seuil de réussite. */
    const PLAIN = '/_override$|^usepassword$|^gradepass$/i';

    /**
     * La clé désigne-t-elle un secret ?
     *
     * @param int|string $key
     */
    public static function is_secret_key($key): bool {
        return is_string($key) && preg_match(self::PATTERN, $key) === 1 && preg_match(self::PLAIN, $key) === 0;
    }

    /**
     * Copie de $value sans secrets. Les objets deviennent des tableaux
     * associatifs (même rendu JSON).
     *
     * @param mixed $value
     * @return mixed
     */
    public static function clean($value) {
        if (is_object($value)) {
            $value = (array)$value;
        }
        if (!is_array($value)) {
            return $value;
        }
        $out = array();
        foreach ($value as $key => $item) {
            if (self::is_secret_key($key) && !is_array($item) && !is_object($item)) {
                $out[$key] = ($item === null || $item === '') ? $item : self::MASK;
            } else {
                $out[$key] = self::clean($item);
            }
        }
        return $out;
    }
}
